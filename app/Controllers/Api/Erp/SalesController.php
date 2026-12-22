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
use App\Services\Erp\Sales;
use App\Services\Erp\Stock;
use MongoDB\BSON\Regex;

/** Sales (Phase 9): customers, sales orders, invoices, customer payments. */
final class SalesController
{
    use Concerns;

    // =============================================================== customers
    public function customers(Request $req): Response
    {
        $m = [];
        if (($a = $this->filter($req, 'active')) !== null) {
            $m['isActive'] = $a === '1';
        }
        if ($c = $this->filter($req, 'city')) {
            $m['address.city'] = $c;
        }
        return $this->search('name', 'code', 'email', 'phone')->paged($req, 'customers', ['code' => 'code', 'name' => 'name', 'limit' => 'creditLimit'], 'name', 'asc', $m, [
            ['$lookup' => ['from' => 'salesOrders', 'let' => ['c' => '$_id'], 'as' => 'o', 'pipeline' => [
                ['$match' => ['$expr' => ['$and' => [['$eq' => ['$tenantId', $this->tid()]], ['$eq' => ['$customer._id', '$$c']]]]]],
                ['$group' => ['_id' => null, 'orders' => ['$sum' => 1],
                              'balance' => ['$sum' => ['$cond' => [['$eq' => ['$invoice.status', 'issued']], '$invoice.balance', 0]]],
                              'last' => ['$max' => '$orderDate']]]]]],
            ['$set' => ['orders' => ['$ifNull' => [['$first' => '$o.orders'], 0]], 'balance' => ['$ifNull' => [['$first' => '$o.balance'], 0]], 'lastOrder' => ['$first' => '$o.last']]],
            ['$project' => ['o' => 0]],
        ]);
    }

    public function customer(Request $req): Response
    {
        $c = $this->doc('customers', $req->param('id'), 'Customer');
        $orders = $this->db()->find('salesOrders', ['tenantId' => $this->tid(), 'customer._id' => $c['_id']], ['sort' => ['orderDate' => -1], 'limit' => 20,
            'projection' => ['number' => 1, 'orderDate' => 1, 'status' => 1, 'totals.total' => 1, 'invoice.number' => 1, 'invoice.balance' => 1, 'invoice.dueDate' => 1, 'invoice.status' => 1]]);
        return Response::json(self::plain(['customer' => $c, 'orders' => $orders, 'outstanding' => number_format(Sales::outstanding($c['_id']) / 100, 2, '.', '')]));
    }

    private const PARTY_UNIQUE = ['uq_tenant_code' => ['code', 'This code is already used.'], 'uq_tenant_email' => ['email', 'Another record has this e-mail address.']];

    public function saveCustomer(Request $req): Response
    {
        $id = $req->param('id');
        $old = $id ? $this->doc('customers', $id, 'Customer') : null;
        $d = Validator::make($req->body(), [
            'code' => ['nullable', 'regex:/^[A-Z0-9_-]{1,20}$/'], 'name' => 'required|string|max:150', 'email' => 'nullable|email|max:150',
            'phone' => 'nullable|string|max:30', 'address_line' => 'nullable|string|max:255', 'city' => 'nullable|string|max:80', 'country' => 'nullable|string|max:80',
            'tax_number' => 'nullable|string|max:40', 'credit_limit' => 'nullable|decimal|min:0|max:10000000000', 'is_active' => 'boolean',
        ], ['credit_limit' => 'credit limit']);
        $doc = ['name' => $d['name'], 'email' => ($d['email'] ?? null) ?: null, 'phone' => $d['phone'] ?? null, 'taxNumber' => $d['tax_number'] ?? null,
                'address' => ['line' => $d['address_line'] ?? null, 'city' => $d['city'] ?? null, 'country' => $d['country'] ?? null],
                'creditLimit' => self::money($d['credit_limit'] ?? 0), 'isActive' => (bool)($d['is_active'] ?? !$old)];
        if ($old) {
            if (!empty($d['code'])) {
                $doc['code'] = $d['code'];
            }
            Unique::guard(fn() => $this->db()->updateOne('customers', ['_id' => $old['_id'], 'tenantId' => $this->tid()], ['$set' => $doc + ['updatedAt' => Database::now()]]), self::PARTY_UNIQUE);
            Audit::record('customers', $old['_id'], 'update', $old, $doc + $old);
            ActivityLogger::log('customer.updated', "Customer {$d['name']} updated", 'customer', $old['_id']);
            return Response::json(null, 'Customer saved.');
        }
        $doc['code'] = ($d['code'] ?? null) ?: $this->nextCode('customers', 'C', 4);
        $nid = Unique::guard(fn() => $this->db()->insertOne('customers', $doc + ['tenantId' => $this->tid(), 'createdAt' => Database::now()]), self::PARTY_UNIQUE);
        ActivityLogger::log('customer.created', "Customer {$doc['code']} {$d['name']} created", 'customer', $nid);
        return Response::json(['id' => (string)$nid, 'code' => $doc['code']], 'Customer created.', 201);
    }

    /** Referenced customers are deactivated (history keeps its snapshots); unused ones are deleted. */
    public function deleteCustomer(Request $req): Response
    {
        $c = $this->doc('customers', $req->param('id'), 'Customer');
        $refs = $this->db()->count('salesOrders', ['tenantId' => $this->tid(), 'customer._id' => $c['_id']]);
        if ($refs > 0) {
            $this->db()->updateOne('customers', ['_id' => $c['_id'], 'tenantId' => $this->tid()], ['$set' => ['isActive' => false, 'updatedAt' => Database::now()]]);
            ActivityLogger::log('customer.deactivated', "Customer {$c['name']} deactivated ($refs orders reference it)", 'customer', $c['_id']);
            return Response::json(['deleted' => false], "The customer has $refs order(s), so it was deactivated instead of deleted.");
        }
        $this->db()->deleteOne('customers', ['_id' => $c['_id'], 'tenantId' => $this->tid()]);
        ActivityLogger::log('customer.deleted', "Customer {$c['name']} deleted", 'customer', $c['_id']);
        return Response::json(['deleted' => true], 'Customer deleted.');
    }

    private function nextCode(string $coll, string $prefix, int $pad): string
    {
        $r = $this->db()->aggregate($coll, [
            ['$match' => ['tenantId' => $this->tid(), 'code' => new Regex('^' . $prefix . '-\d+$')]],
            ['$group' => ['_id' => null, 'n' => ['$max' => ['$toInt' => ['$substrCP' => ['$code', strlen($prefix) + 1, 10]]]]]],
        ]);
        return $prefix . '-' . str_pad((string)(($r[0]['n'] ?? 0) + 1), $pad, '0', STR_PAD_LEFT);
    }

    // ================================================================== orders
    public function orders(Request $req): Response
    {
        $m = [];
        if (($s = $this->filter($req, 'status')) && in_array($s, ['draft', 'confirmed', 'delivered', 'cancelled'], true)) {
            $m['status'] = $s;
        }
        if ($c = Database::id($this->filter($req, 'customer'))) {
            $m['customer._id'] = $c;
        }
        if ($w = Database::id($this->filter($req, 'warehouse'))) {
            $m['warehouseId'] = $w;
        }
        if ($r = (new ListQuery($req->query(), ['d' => 'orderDate'], 'd'))->range()) {
            $m['orderDate'] = $r;
        }
        return $this->search('number', 'customer.name', 'invoice.number')->paged($req, 'salesOrders',
            ['date' => 'orderDate', 'number' => 'number', 'total' => 'totals.total', 'status' => 'status'], 'date', 'desc', $m, [
                ['$project' => ['number' => 1, 'customer' => 1, 'orderDate' => 1, 'status' => 1, 'totals' => 1, 'lines' => ['$size' => '$items'],
                                'invoice' => ['number' => '$invoice.number', 'balance' => '$invoice.balance', 'status' => '$invoice.status', 'dueDate' => '$invoice.dueDate']]],
            ]);
    }

    public function order(Request $req): Response
    {
        $o = $this->doc('salesOrders', $req->param('id'), 'Sales order');
        $w = $this->db()->findById('warehouses', $o['warehouseId'], [], ['projection' => ['code' => 1, 'name' => 1]]);
        $cust = $this->db()->findById('customers', $o['customer']['_id'], [], ['projection' => ['email' => 1, 'phone' => 1, 'address' => 1, 'taxNumber' => 1]]);
        $users = array_filter([$o['createdBy'] ?? null, $o['confirmedBy'] ?? null]);
        $names = [];
        foreach ($users ? $this->db()->find('users', ['_id' => ['$in' => array_values($users)]], ['projection' => ['name' => 1]]) : [] as $u) {
            $names[(string)$u['_id']] = $u['name'];
        }
        if (!TenantContext::canAny('finance.view', 'reports.view', 'inventory.view')) {      // cost/margin is internal
            unset($o['totals']['cost']);
            foreach ($o['items'] as &$it) {
                unset($it['unitCost']);
            }
            unset($it);
        }
        $tenant = TenantContext::tenant();
        return Response::json(self::plain(['order' => $o, 'warehouse' => $w, 'customer' => $cust,
            'createdByName' => $names[(string)($o['createdBy'] ?? '')] ?? null, 'confirmedByName' => $names[(string)($o['confirmedBy'] ?? '')] ?? null,
            'company' => ['name' => $tenant['name'], 'address' => $tenant['address'] ?? null, 'taxNumber' => $tenant['taxNumber'] ?? null,
                          'email' => $tenant['email'], 'phone' => $tenant['phone'] ?? null, 'currency' => $tenant['settings']['currency']]]));
    }

    private function orderInput(Request $req): array
    {
        $d = Validator::make($req->body(), ['customer_id' => 'required|string|max:24', 'warehouse_id' => 'required|string|max:24',
            'order_date' => 'required|date', 'notes' => 'nullable|string|max:500'], ['customer_id' => 'customer', 'warehouse_id' => 'warehouse']);
        if ($d['order_date'] > date('Y-m-d')) {
            throw ValidationException::field('order_date', 'The order date cannot be in the future.');
        }
        $lines = Validator::rows($req->input('items'), 'items', ['product_id' => 'required|string|max:24', 'qty' => 'required|integer|min:1|max:1000000',
            'discount_pct' => 'nullable|numeric|min:0|max:100'], 1, 200, ['qty' => 'quantity', 'discount_pct' => 'discount']);
        $c = Sales::customer($d['customer_id']);
        $w = Stock::warehouse($d['warehouse_id']);
        [$items, $totals, $rate] = Sales::build($lines);
        return ['customer' => ['_id' => $c['_id'], 'code' => $c['code'], 'name' => $c['name']], 'warehouseId' => $w['_id'],
                'orderDate' => Database::date($d['order_date'] . ' ' . date('H:i:s')), 'taxRate' => $rate, 'notes' => $d['notes'] ?? null,
                'items' => $items, 'totals' => $totals];
    }

    public function createOrder(Request $req): Response
    {
        $doc = $this->orderInput($req);
        $id = $this->db()->transaction(function (Database $db) use ($doc) {
            $doc += ['tenantId' => $this->tid(), 'number' => $db->nextNumber($this->tid(), 'SO'), 'status' => 'draft', 'invoice' => null,
                     'createdBy' => TenantContext::userId(), 'confirmedBy' => null, 'confirmedAt' => null, 'createdAt' => Database::now()];
            $id = $db->insertOne('salesOrders', $doc);
            ActivityLogger::log('sales.created', "Draft order {$doc['number']} for {$doc['customer']['name']}", 'sales_order', $id);
            return $id;
        });
        $confirm = (bool)$req->input('confirm');
        if ($confirm) {
            if (!TenantContext::can('sales.confirm')) {
                throw HttpException::forbidden('The draft was saved, but you are not allowed to confirm orders.');
            }
            $r = Sales::confirm($this->doc('salesOrders', $id, 'Sales order'));
            return Response::json(['id' => (string)$id, 'invoice' => $r['invoice']], "Order confirmed; invoice {$r['invoice']} issued.", 201);
        }
        return Response::json(['id' => (string)$id], 'Draft order saved.', 201);
    }

    public function updateOrder(Request $req): Response
    {
        $o = $this->doc('salesOrders', $req->param('id'), 'Sales order');
        $doc = $this->orderInput($req);
        $r = $this->db()->updateOne('salesOrders', ['_id' => $o['_id'], 'tenantId' => $this->tid(), 'status' => 'draft'], ['$set' => $doc + ['updatedAt' => Database::now()]]);
        if ($r['matched'] === 0) {
            throw HttpException::conflict('Only draft orders can be edited.');
        }
        ActivityLogger::log('sales.updated', "Draft order {$o['number']} edited", 'sales_order', $o['_id']);
        return Response::json(null, 'Draft saved.');
    }

    public function deleteOrder(Request $req): Response
    {
        $o = $this->doc('salesOrders', $req->param('id'), 'Sales order');
        if ($this->db()->deleteOne('salesOrders', ['_id' => $o['_id'], 'tenantId' => $this->tid(), 'status' => 'draft']) === 0) {
            throw HttpException::conflict('Only drafts can be deleted; cancel a confirmed order instead.');
        }
        ActivityLogger::log('sales.deleted', "Draft order {$o['number']} deleted", 'sales_order', $o['_id']);
        return Response::json(null, 'Draft deleted.');
    }

    public function orderAction(Request $req): Response
    {
        $o = $this->doc('salesOrders', $req->param('id'), 'Sales order');
        switch ((string)$req->param('action')) {
            case 'confirm':
                if (!TenantContext::can('sales.confirm')) {
                    throw HttpException::forbidden();
                }
                $r = Sales::confirm($o);
                return Response::json($r + ['products' => null, 'warehouse' => null], "Order confirmed; invoice {$r['invoice']} issued.");
            case 'deliver':
                $u = $this->db()->updateOne('salesOrders', ['_id' => $o['_id'], 'tenantId' => $this->tid(), 'status' => 'confirmed'],
                    ['$set' => ['status' => 'delivered', 'updatedAt' => Database::now()]]);
                if ($u['matched'] === 0) {
                    throw HttpException::conflict('Only confirmed orders can be marked as delivered.');
                }
                ActivityLogger::log('sales.delivered', "Order {$o['number']} delivered", 'sales_order', $o['_id']);
                return Response::json(null, 'Order marked as delivered.');
            case 'cancel':
                $d = Validator::make($req->body(), ['reason' => 'required|string|max:200']);
                Sales::cancel($o, $d['reason']);
                return Response::json(null, $o['status'] === 'draft' ? 'Order cancelled.' : 'Order cancelled: stock returned, invoice voided and the journal reversed.');
        }
        throw HttpException::notFound('Action');
    }

    // ================================================================ invoices
    public function invoices(Request $req): Response
    {
        $m = ['invoice' => ['$type' => 'object']];
        $s = $this->filter($req, 'status');
        $now = Database::now();
        if ($s === 'open') {
            $m += ['invoice.status' => 'issued', 'invoice.balance' => ['$gt' => Database::money(0)]];
        } elseif ($s === 'overdue') {
            $m += ['invoice.status' => 'issued', 'invoice.balance' => ['$gt' => Database::money(0)], 'invoice.dueDate' => ['$lt' => $now]];
        } elseif ($s === 'paid') {
            $m += ['invoice.status' => 'issued', 'invoice.balance' => Database::money(0)];
        } elseif ($s === 'void') {
            $m['invoice.status'] = 'void';
        }
        if ($c = Database::id($this->filter($req, 'customer'))) {
            $m['customer._id'] = $c;
        }
        return $this->search('invoice.number', 'customer.name', 'number')->paged($req, 'salesOrders',
            ['date' => 'invoice.date', 'due' => 'invoice.dueDate', 'balance' => 'invoice.balance', 'total' => 'invoice.total'], 'date', 'desc', $m, [
                ['$project' => ['number' => 1, 'customer' => 1, 'status' => 1, 'invoice.number' => 1, 'invoice.date' => 1, 'invoice.dueDate' => 1, 'invoice.total' => 1,
                                'invoice.amountPaid' => 1, 'invoice.balance' => 1, 'invoice.status' => 1,
                                'daysOverdue' => ['$cond' => [['$and' => [['$gt' => ['$invoice.balance', 0]], ['$lt' => ['$invoice.dueDate', $now]]]],
                                    ['$dateDiff' => ['startDate' => '$invoice.dueDate', 'endDate' => $now, 'unit' => 'day']], 0]]]],
            ]);
    }

    /** Receivables ageing from the vw_invoice_balances view (read-only view over salesOrders). */
    public function ageing(Request $req): Response
    {
        $rows = $this->db()->aggregate('vw_invoice_balances', [
            ['$match' => ['tenantId' => $this->tid(), 'balance' => ['$gt' => Database::money(0)]]],
            ['$group' => ['_id' => '$ageingBucket', 'invoices' => ['$sum' => 1], 'amount' => ['$sum' => '$balance']]],
        ]);
        $order = ['current', '1-30', '31-60', '61-90', '90+'];
        $by = array_column(self::plain($rows), null, 'id');
        return Response::json(array_map(fn($b) => ['bucket' => $b, 'invoices' => $by[$b]['invoices'] ?? 0, 'amount' => $by[$b]['amount'] ?? '0'], $order));
    }

    public function payment(Request $req): Response
    {
        $o = $this->doc('salesOrders', $req->param('id'), 'Sales order');
        $d = Validator::make($req->body(), ['amount' => 'required|decimal|gt:0|max:10000000000', 'method' => 'required|in:cash,bank_transfer,cheque,card',
            'date' => 'required|date', 'reference' => 'nullable|string|max:60']);
        if ($d['date'] > date('Y-m-d')) {
            throw ValidationException::field('date', 'The payment date cannot be in the future.');
        }
        $no = Sales::pay($o, Database::cents($d['amount']), $d['method'], $d['date'], $d['reference'] ?? null);
        return Response::json(['receipt' => $no], "Payment $no recorded.", 201);
    }
}
