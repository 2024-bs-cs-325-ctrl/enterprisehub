<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Core\Unique;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\ActivityLogger;
use App\Services\Erp\Audit;
use App\Services\Erp\Notifier;
use App\Services\Erp\Procurement;
use App\Services\Erp\Stock;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;

/** Procurement (Phase 10): suppliers, purchase requests, purchase orders, goods receipts, supplier invoices and payments. */
final class ProcurementController
{
    use Concerns;

    // =============================================================== suppliers
    public function suppliers(Request $req): Response
    {
        $m = [];
        if (($a = $this->filter($req, 'active')) !== null) {
            $m['isActive'] = $a === '1';
        }
        return $this->search('name', 'code', 'email', 'contactPerson')->paged($req, 'suppliers', ['code' => 'code', 'name' => 'name'], 'name', 'asc', $m, [
            ['$lookup' => ['from' => 'supplierInvoices', 'let' => ['s' => '$_id'], 'as' => 'i', 'pipeline' => [
                ['$match' => ['$expr' => ['$and' => [['$eq' => ['$tenantId', $this->tid()]], ['$eq' => ['$supplier._id', '$$s']], ['$eq' => ['$status', 'open']]]]]],
                ['$group' => ['_id' => null, 'payable' => ['$sum' => '$balance'], 'invoices' => ['$sum' => 1]]]]]],
            ['$set' => ['payable' => ['$ifNull' => [['$first' => '$i.payable'], 0]]]], ['$project' => ['i' => 0]],
        ]);
    }

    public function saveSupplier(Request $req): Response
    {
        $id = $req->param('id');
        $old = $id ? $this->doc('suppliers', $id, 'Supplier') : null;
        $d = Validator::make($req->body(), [
            'code' => ['nullable', 'regex:/^[A-Z0-9_-]{1,20}$/'], 'name' => 'required|string|max:150', 'contact_person' => 'nullable|string|max:120',
            'email' => 'nullable|email|max:150', 'phone' => 'nullable|string|max:30', 'address_line' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:80', 'country' => 'nullable|string|max:80', 'tax_number' => 'nullable|string|max:40',
            'payment_terms_days' => 'required|integer|min:0|max:365', 'is_active' => 'boolean',
        ], ['payment_terms_days' => 'payment terms']);
        $doc = ['name' => $d['name'], 'contactPerson' => $d['contact_person'] ?? null, 'email' => ($d['email'] ?? null) ?: null, 'phone' => $d['phone'] ?? null,
                'address' => ['line' => $d['address_line'] ?? null, 'city' => $d['city'] ?? null, 'country' => $d['country'] ?? null],
                'taxNumber' => $d['tax_number'] ?? null, 'paymentTermsDays' => $d['payment_terms_days'], 'isActive' => (bool)($d['is_active'] ?? !$old)];
        $map = ['uq_tenant_code' => ['code', 'This supplier code is already used.'], 'uq_tenant_email' => ['email', 'Another supplier has this e-mail address.']];
        if ($old) {
            if (!empty($d['code'])) {
                $doc['code'] = $d['code'];
            }
            Unique::guard(fn() => $this->db()->updateOne('suppliers', ['_id' => $old['_id'], 'tenantId' => $this->tid()], ['$set' => $doc + ['updatedAt' => Database::now()]]), $map);
            Audit::record('suppliers', $old['_id'], 'update', $old, $doc + $old);
            ActivityLogger::log('supplier.updated', "Supplier {$d['name']} updated", 'supplier', $old['_id']);
            return Response::json(null, 'Supplier saved.');
        }
        $r = $this->db()->aggregate('suppliers', [['$match' => ['tenantId' => $this->tid(), 'code' => new Regex('^S-\d+$')]],
            ['$group' => ['_id' => null, 'n' => ['$max' => ['$toInt' => ['$substrCP' => ['$code', 2, 10]]]]]]]);
        $doc['code'] = ($d['code'] ?? null) ?: 'S-' . str_pad((string)(($r[0]['n'] ?? 0) + 1), 3, '0', STR_PAD_LEFT);
        $nid = Unique::guard(fn() => $this->db()->insertOne('suppliers', $doc + ['tenantId' => $this->tid(), 'createdAt' => Database::now()]), $map);
        ActivityLogger::log('supplier.created', "Supplier {$doc['code']} {$d['name']} created", 'supplier', $nid);
        return Response::json(['id' => (string)$nid, 'code' => $doc['code']], 'Supplier created.', 201);
    }

    public function deleteSupplier(Request $req): Response
    {
        $s = $this->doc('suppliers', $req->param('id'), 'Supplier');
        if ($this->db()->exists('purchaseOrders', ['tenantId' => $this->tid(), 'supplier._id' => $s['_id']])) {
            $this->db()->updateOne('suppliers', ['_id' => $s['_id'], 'tenantId' => $this->tid()], ['$set' => ['isActive' => false, 'updatedAt' => Database::now()]]);
            return Response::json(['deleted' => false], 'The supplier has purchase orders, so it was deactivated instead of deleted.');
        }
        $this->db()->deleteOne('suppliers', ['_id' => $s['_id'], 'tenantId' => $this->tid()]);
        ActivityLogger::log('supplier.deleted', "Supplier {$s['name']} deleted", 'supplier', $s['_id']);
        return Response::json(['deleted' => true], 'Supplier deleted.');
    }

    // ======================================================= purchase requests
    public function requests(Request $req): Response
    {
        $m = [];
        if (!TenantContext::canAny('procurement.view', 'procurement.approve')) {
            $m['requestedBy'] = TenantContext::userId();              // requesters see their own
        }
        if (($s = $this->filter($req, 'status')) && in_array($s, ['draft', 'submitted', 'approved', 'rejected', 'ordered'], true)) {
            $m['status'] = $s;
        }
        return $this->search('number', 'justification')->paged($req, 'purchaseRequests', ['date' => 'date', 'number' => 'number'], 'date', 'desc', $m, [
            ['$lookup' => ['from' => 'users', 'localField' => 'requestedBy', 'foreignField' => '_id', 'as' => 'u', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$lookup' => ['from' => 'departments', 'localField' => 'departmentId', 'foreignField' => '_id', 'as' => 'd', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$set' => ['requester' => ['$first' => '$u.name'], 'department' => ['$first' => '$d.name'],
                        'estimate' => ['$sum' => ['$map' => ['input' => '$items', 'in' => ['$multiply' => ['$$this.qty', ['$ifNull' => ['$$this.estUnitCost', 0]]]]]]]]],
            ['$project' => ['u' => 0, 'd' => 0]],
        ]);
    }

    public function createRequest(Request $req): Response
    {
        $d = Validator::make($req->body(), ['department_id' => 'nullable|exists:departments', 'required_by' => 'nullable|date',
            'justification' => 'required|string|max:500', 'submit' => 'boolean'], ['required_by' => 'required-by date']);
        $lines = Validator::rows($req->input('items'), 'items', ['product_id' => 'required|string|max:24', 'qty' => 'required|integer|min:1|max:1000000']);
        if (!empty($d['required_by']) && $d['required_by'] < date('Y-m-d')) {
            throw ValidationException::field('required_by', 'The required-by date cannot be in the past.');
        }
        $items = [];
        foreach ($lines as $i => $l) {
            $p = Stock::product($l['product_id'], "items.$i.product_id");
            $items[] = ['productId' => $p['_id'], 'sku' => $p['sku'], 'name' => $p['name'], 'qty' => $l['qty'], 'estUnitCost' => $p['avgCost']];
        }
        $status = !empty($d['submit']) ? 'submitted' : 'draft';
        $no = $this->db()->nextNumber($this->tid(), 'PR');
        $id = $this->db()->insertOne('purchaseRequests', ['tenantId' => $this->tid(), 'number' => $no, 'requestedBy' => TenantContext::userId(),
            'departmentId' => Database::id($d['department_id'] ?? null), 'date' => Database::now(), 'requiredBy' => self::day($d['required_by'] ?? null),
            'justification' => $d['justification'], 'status' => $status, 'items' => $items, 'review' => null, 'createdAt' => Database::now()]);
        ActivityLogger::log('procurement.request', "Purchase request $no " . ($status === 'submitted' ? 'submitted' : 'drafted'), 'purchase_request', $id);
        if ($status === 'submitted') {
            Notifier::toPermission('procurement.approve', 'purchase_request', "Purchase request $no", 'A purchase request is waiting for approval.', '/procurement/requests', TenantContext::userId());
        }
        return Response::json(['id' => (string)$id, 'number' => $no], $status === 'submitted' ? "Request $no submitted for approval." : "Request $no saved as draft.", 201);
    }

    public function requestAction(Request $req): Response
    {
        $pr = $this->doc('purchaseRequests', $req->param('id'), 'Purchase request');
        $action = (string)$req->param('action');
        if ($action === 'submit') {
            if ((string)$pr['requestedBy'] !== (string)TenantContext::userId()) {
                throw HttpException::forbidden('Only the requester can submit this request.');
            }
            $this->transition($pr, 'draft', 'submitted', null);
            Notifier::toPermission('procurement.approve', 'purchase_request', "Purchase request {$pr['number']}", 'A purchase request is waiting for approval.', '/procurement/requests', TenantContext::userId());
            return Response::json(null, 'Request submitted for approval.');
        }
        if (!in_array($action, ['approve', 'reject'], true)) {
            throw HttpException::notFound('Action');
        }
        if (!TenantContext::can('procurement.approve')) {
            throw HttpException::forbidden();
        }
        if ((string)$pr['requestedBy'] === (string)TenantContext::userId()) {
            throw HttpException::forbidden('You cannot approve your own request (segregation of duties).');
        }
        $d = Validator::make($req->body(), ['comment' => ($action === 'reject' ? 'required' : 'nullable') . '|string|max:255']);
        $to = $action === 'approve' ? 'approved' : 'rejected';
        $this->transition($pr, 'submitted', $to, $d['comment'] ?? null);
        Notifier::toUsers([$pr['requestedBy']], 'purchase_request', "Purchase request {$pr['number']} $to", $d['comment'] ?? "Your request was $to.", '/procurement/requests');
        return Response::json(null, "Request $to.");
    }

    private function transition(array $pr, string $from, string $to, ?string $comment): void
    {
        $set = ['status' => $to, 'updatedAt' => Database::now()];
        if ($to !== 'submitted') {
            $set['review'] = ['by' => TenantContext::userId(), 'byName' => TenantContext::user()['name'] ?? null, 'at' => Database::now(), 'comment' => $comment];
        }
        $r = $this->db()->updateOne('purchaseRequests', ['_id' => $pr['_id'], 'tenantId' => $this->tid(), 'status' => $from], ['$set' => $set]);
        if ($r['matched'] === 0) {
            throw HttpException::conflict("The request is no longer $from.");
        }
        ActivityLogger::log("procurement.request_$to", "Purchase request {$pr['number']} $to", 'purchase_request', $pr['_id']);
    }

    // ========================================================= purchase orders
    public function orders(Request $req): Response
    {
        $m = [];
        if (($s = $this->filter($req, 'status')) && in_array($s, ['draft', 'approved', 'partially_received', 'received', 'cancelled'], true)) {
            $m['status'] = $s;
        }
        if ($sup = Database::id($this->filter($req, 'supplier'))) {
            $m['supplier._id'] = $sup;
        }
        if ($r = (new ListQuery($req->query(), ['d' => 'orderDate'], 'd'))->range()) {
            $m['orderDate'] = $r;
        }
        return $this->search('number', 'supplier.name')->paged($req, 'purchaseOrders', ['date' => 'orderDate', 'number' => 'number', 'total' => 'totals.total'], 'date', 'desc', $m, [
            ['$lookup' => ['from' => 'warehouses', 'localField' => 'warehouseId', 'foreignField' => '_id', 'as' => 'w', 'pipeline' => [['$project' => ['code' => 1]]]]],
            ['$project' => ['number' => 1, 'supplier' => 1, 'orderDate' => 1, 'expectedDate' => 1, 'status' => 1, 'totals' => 1, 'warehouse' => ['$first' => '$w.code'],
                            'progress' => ['$round' => [['$multiply' => [['$divide' => [['$sum' => '$items.qtyReceived'], ['$max' => [1, ['$sum' => '$items.qtyOrdered']]]]], 100]], 0]]]],
        ]);
    }

    public function order(Request $req): Response
    {
        $po = $this->doc('purchaseOrders', $req->param('id'), 'Purchase order');
        $inv = $this->db()->find('supplierInvoices', ['tenantId' => $this->tid(), 'purchaseOrderId' => $po['_id']], ['sort' => ['date' => 1]]);
        $w = $this->db()->findById('warehouses', $po['warehouseId'], [], ['projection' => ['code' => 1, 'name' => 1]]);
        $sup = $this->db()->findById('suppliers', $po['supplier']['_id'], [], ['projection' => ['email' => 1, 'phone' => 1, 'address' => 1, 'contactPerson' => 1, 'paymentTermsDays' => 1]]);
        return Response::json(self::plain(['order' => $po, 'invoices' => $inv, 'warehouse' => $w, 'supplier' => $sup,
            'uninvoiced' => number_format(Procurement::uninvoiced($po) / 100, 2, '.', ''),
            'company' => ['name' => TenantContext::tenant()['name'], 'currency' => TenantContext::setting('currency')]]));
    }

    private function poInput(Request $req): array
    {
        $d = Validator::make($req->body(), ['supplier_id' => 'required|string|max:24', 'warehouse_id' => 'required|string|max:24', 'order_date' => 'required|date',
            'expected_date' => 'nullable|date|after_or_equal:order_date', 'notes' => 'nullable|string|max:500', 'purchase_request_id' => 'nullable|exists:purchaseRequests'],
            ['supplier_id' => 'supplier', 'warehouse_id' => 'warehouse', 'expected_date' => 'expected delivery date']);
        $lines = Validator::rows($req->input('items'), 'items', ['product_id' => 'required|string|max:24', 'qty' => 'required|integer|min:1|max:1000000',
            'unit_cost' => 'required|decimal|min:0|max:1000000000'], 1, 200, ['unit_cost' => 'unit cost']);
        $s = Procurement::supplier($d['supplier_id']);
        $w = Stock::warehouse($d['warehouse_id']);
        $rate = (float)TenantContext::setting('salesTaxRate', 0);
        [$items, $totals] = Procurement::build($lines, $rate);
        return ['supplier' => ['_id' => $s['_id'], 'code' => $s['code'], 'name' => $s['name']], 'warehouseId' => $w['_id'],
                'orderDate' => Database::date($d['order_date'] . ' ' . date('H:i:s')), 'expectedDate' => !empty($d['expected_date']) ? Database::date($d['expected_date'] . ' 23:59:59') : null,
                'taxRate' => fmod($rate, 1.0) === 0.0 ? (int)$rate : $rate, 'notes' => $d['notes'] ?? null,
                'purchaseRequestId' => Database::id($d['purchase_request_id'] ?? null), 'items' => $items, 'totals' => $totals];
    }

    public function createOrder(Request $req): Response
    {
        $doc = $this->poInput($req);
        $id = $this->db()->transaction(function (Database $db) use ($doc) {
            if ($doc['purchaseRequestId']) {
                $r = $db->updateOne('purchaseRequests', ['_id' => $doc['purchaseRequestId'], 'tenantId' => $this->tid(), 'status' => 'approved'],
                    ['$set' => ['status' => 'ordered', 'updatedAt' => Database::now()]]);
                if ($r['matched'] === 0) {
                    throw ValidationException::field('purchase_request_id', 'Only an approved purchase request can be turned into an order.');
                }
            }
            $doc += ['tenantId' => $this->tid(), 'number' => $db->nextNumber($this->tid(), 'PO'), 'status' => 'draft', 'receipts' => [],
                     'createdBy' => TenantContext::userId(), 'approvedBy' => null, 'approvedAt' => null, 'createdAt' => Database::now()];
            $id = $db->insertOne('purchaseOrders', $doc);
            ActivityLogger::log('procurement.po_created', "Purchase order {$doc['number']} drafted for {$doc['supplier']['name']}", 'purchase_order', $id);
            return $id;
        });
        return Response::json(['id' => (string)$id], 'Purchase order saved as draft.', 201);
    }

    public function updateOrder(Request $req): Response
    {
        $po = $this->doc('purchaseOrders', $req->param('id'), 'Purchase order');
        $doc = $this->poInput($req);
        unset($doc['purchaseRequestId']);
        $r = $this->db()->updateOne('purchaseOrders', ['_id' => $po['_id'], 'tenantId' => $this->tid(), 'status' => 'draft'], ['$set' => $doc + ['updatedAt' => Database::now()]]);
        if ($r['matched'] === 0) {
            throw HttpException::conflict('Only draft purchase orders can be edited.');
        }
        return Response::json(null, 'Purchase order saved.');
    }

    public function orderAction(Request $req): Response
    {
        $po = $this->doc('purchaseOrders', $req->param('id'), 'Purchase order');
        $action = (string)$req->param('action');
        switch ($action) {
            case 'approve':
                if (!TenantContext::can('procurement.approve')) {
                    throw HttpException::forbidden();
                }
                $r = $this->db()->updateOne('purchaseOrders', ['_id' => $po['_id'], 'tenantId' => $this->tid(), 'status' => 'draft'],
                    ['$set' => ['status' => 'approved', 'approvedBy' => TenantContext::userId(), 'approvedAt' => Database::now(), 'updatedAt' => Database::now()]]);
                if ($r['matched'] === 0) {
                    throw HttpException::conflict('Only a draft can be approved.');
                }
                ActivityLogger::log('procurement.po_approved', "Purchase order {$po['number']} approved (" . (string)$po['totals']['total'] . ')', 'purchase_order', $po['_id']);
                Notifier::toPermission('procurement.receive', 'po_approved', "PO {$po['number']} approved", "Goods from {$po['supplier']['name']} can now be received.", '/procurement/orders/' . $po['_id']);
                return Response::json(null, 'Purchase order approved.');
            case 'receive':
                if (!TenantContext::can('procurement.receive')) {
                    throw HttpException::forbidden();
                }
                $d = Validator::make($req->body(), ['date' => 'required|date', 'notes' => 'nullable|string|max:255']);
                if ($d['date'] > date('Y-m-d')) {
                    throw ValidationException::field('date', 'The receipt date cannot be in the future.');
                }
                $lines = array_values(array_filter(Validator::rows($req->input('lines'), 'lines',
                    ['product_id' => 'required|string|max:24', 'qty' => 'nullable|integer|min:0|max:1000000']), fn($l) => (int)($l['qty'] ?? 0) > 0));
                $grn = Procurement::receive($po, $lines, $d['date'], $d['notes'] ?? null);
                return Response::json(['grn' => $grn], "Goods receipt $grn recorded; stock updated.", 201);
            case 'cancel':
                if (!TenantContext::can('procurement.manage')) {
                    throw HttpException::forbidden();
                }
                $d = Validator::make($req->body(), ['reason' => 'required|string|max:200']);
                $r = $this->db()->updateOne('purchaseOrders', ['_id' => $po['_id'], 'tenantId' => $this->tid(), 'status' => ['$in' => ['draft', 'approved']], 'receipts' => ['$size' => 0]],
                    ['$set' => ['status' => 'cancelled', 'notes' => mb_substr(trim(($po['notes'] ?? '') . ' Cancelled: ' . $d['reason']), 0, 500), 'updatedAt' => Database::now()]]);
                if ($r['matched'] === 0) {
                    throw HttpException::conflict('Only orders without receipts can be cancelled.');
                }
                ActivityLogger::log('procurement.po_cancelled', "Purchase order {$po['number']} cancelled: {$d['reason']}", 'purchase_order', $po['_id']);
                return Response::json(null, 'Purchase order cancelled.');
            case 'invoice':
                if (!TenantContext::can('procurement.payments')) {
                    throw HttpException::forbidden();
                }
                $d = Validator::make($req->body(), ['invoice_number' => 'required|string|max:40', 'date' => 'required|date'], ['invoice_number' => 'supplier invoice number']);
                if ($d['date'] > date('Y-m-d')) {
                    throw ValidationException::field('date', 'The invoice date cannot be in the future.');
                }
                $r = Procurement::invoice($po, $d['invoice_number'], $d['date']);
                return Response::json(['id' => (string)$r['id']], 'Supplier invoice recorded (' . number_format($r['total'] / 100, 2) . ').', 201);
        }
        throw HttpException::notFound('Action');
    }

    // ======================================================= supplier invoices
    public function invoices(Request $req): Response
    {
        $m = [];
        $s = $this->filter($req, 'status');
        if ($s === 'open') {
            $m += ['status' => 'open', 'balance' => ['$gt' => Database::money(0)]];
        } elseif ($s === 'overdue') {
            $m += ['status' => 'open', 'balance' => ['$gt' => Database::money(0)], 'dueDate' => ['$lt' => Database::now()]];
        } elseif ($s === 'paid') {
            $m += ['balance' => Database::money(0)];
        }
        if ($sup = Database::id($this->filter($req, 'supplier'))) {
            $m['supplier._id'] = $sup;
        }
        return $this->search('invoiceNumber', 'supplier.name')->paged($req, 'supplierInvoices', ['date' => 'date', 'due' => 'dueDate', 'balance' => 'balance'], 'due', 'asc', $m, [
            ['$lookup' => ['from' => 'purchaseOrders', 'localField' => 'purchaseOrderId', 'foreignField' => '_id', 'as' => 'po', 'pipeline' => [['$project' => ['number' => 1]]]]],
            ['$set' => ['poNumber' => ['$first' => '$po.number']]], ['$project' => ['po' => 0]],
        ]);
    }

    public function payInvoice(Request $req): Response
    {
        $si = $this->doc('supplierInvoices', $req->param('id'), 'Supplier invoice');
        $d = Validator::make($req->body(), ['amount' => 'required|decimal|gt:0|max:10000000000', 'method' => 'required|in:cash,bank_transfer,cheque,card',
            'date' => 'required|date', 'reference' => 'nullable|string|max:60']);
        if ($d['date'] > date('Y-m-d')) {
            throw ValidationException::field('date', 'The payment date cannot be in the future.');
        }
        $no = Procurement::pay($si, Database::cents($d['amount']), $d['method'], $d['date'], $d['reference'] ?? null);
        return Response::json(['payment' => $no], "Payment $no recorded.", 201);
    }
}
