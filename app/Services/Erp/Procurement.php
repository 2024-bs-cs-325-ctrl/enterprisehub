<?php
declare(strict_types=1);

namespace App\Services\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Services\ActivityLogger;

/**
 * Procure-to-pay:
 *   purchase request ─approve─▶ purchase order (draft ─approve─▶ approved)
 *   ─receive (one or more GRNs)─▶ partially_received / received
 *   ─supplier invoice (3-way match: only what was received)─▶ payment
 *
 * Postings:  receipt   Dr Inventory          Cr GRNI (goods received not invoiced)
 *            invoice   Dr GRNI + Input tax   Cr Accounts payable
 *            payment   Dr Accounts payable   Cr Bank/Cash
 */
final class Procurement
{
    private static function db(): Database
    {
        return Database::instance();
    }

    public static function supplier(string $id): array
    {
        $oid = Database::id($id);
        $s = $oid ? self::db()->findOne('suppliers', ['_id' => $oid, 'tenantId' => TenantContext::requireTenantId()]) : null;
        if (!$s || !$s['isActive']) {
            throw ValidationException::field('supplier_id', 'The selected supplier is invalid or inactive.');
        }
        return $s;
    }

    /** PO items + totals from validated lines (product_id, qty, unit_cost). */
    public static function build(array $lines, float $taxRate): array
    {
        $items = [];
        $sub = 0;
        $seen = [];
        foreach ($lines as $i => $l) {
            $p = Stock::product($l['product_id'], "items.$i.product_id");
            if (isset($seen[(string)$p['_id']])) {
                throw ValidationException::field("items.$i.product_id", "{$p['sku']} appears twice.");
            }
            $seen[(string)$p['_id']] = true;
            $cost = Database::cents($l['unit_cost']);
            $total = $cost * (int)$l['qty'];
            $sub += $total;
            $items[] = ['productId' => $p['_id'], 'sku' => $p['sku'], 'name' => $p['name'], 'qtyOrdered' => (int)$l['qty'], 'qtyReceived' => 0,
                        'unitCost' => Database::money($cost), 'lineTotal' => Database::money($total)];
        }
        $tax = (int)round($sub * $taxRate / 100);
        return [$items, ['subtotal' => Database::money($sub), 'tax' => Database::money($tax), 'total' => Database::money($sub + $tax)]];
    }

    /** Receive goods against an approved PO (each line at most what is still open). */
    public static function receive(array $po, array $lines, string $date, ?string $notes): string
    {
        $tid = TenantContext::requireTenantId();
        $r = self::db()->transaction(function (Database $db) use ($po, $lines, $date, $notes, $tid) {
            $po = $db->findOne('purchaseOrders', ['_id' => $po['_id'], 'tenantId' => $tid, 'status' => ['$in' => ['approved', 'partially_received']]])
                ?? throw HttpException::conflict('Goods can only be received against an approved purchase order.');
            $grn = $db->nextNumber($tid, 'GRN');
            $ref = ['type' => 'goods_receipt', 'id' => $po['_id'], 'number' => $grn];
            $value = 0;
            $rLines = [];
            $byProduct = [];
            foreach ($po['items'] as $k => $it) {
                $byProduct[(string)$it['productId']] = $k;
            }
            foreach ($lines as $i => $l) {
                $k = $byProduct[$l['product_id']] ?? throw ValidationException::field("lines.$i.product_id", 'This product is not on the purchase order.');
                $it = $po['items'][$k];
                $open = (int)$it['qtyOrdered'] - (int)$it['qtyReceived'];
                if ($l['qty'] > $open) {
                    throw ValidationException::field("lines.$i.qty", "Only $open of {$it['sku']} are still open on this order.");
                }
                $p = $db->findOne('products', ['_id' => $it['productId'], 'tenantId' => $tid]);
                $cost = Database::cents($it['unitCost']);
                Stock::receive($p, $po['warehouseId'], (int)$l['qty'], $cost, 'purchase_receipt', $ref, null, $notes);
                $po['items'][$k]['qtyReceived'] = (int)$it['qtyReceived'] + (int)$l['qty'];
                $value += $cost * (int)$l['qty'];
                $rLines[] = ['productId' => $it['productId'], 'sku' => $it['sku'], 'qty' => (int)$l['qty'], 'unitCost' => $it['unitCost']];
            }
            if (!$rLines) {
                throw ValidationException::field('lines', 'Enter a quantity for at least one product.');
            }
            $when = Database::date("$date " . date('H:i:s'));
            $je = Ledger::post($when, "Goods received $grn ({$po['number']})", 'goods_receipt', [['INVENTORY', $value, 0], ['GRNI', 0, $value]],
                ['id' => $po['_id'], 'number' => $grn, 'party' => $po['supplier']['name']]);
            $complete = array_reduce($po['items'], fn($c, $it) => $c && (int)$it['qtyReceived'] >= (int)$it['qtyOrdered'], true);
            $u = $db->updateOne('purchaseOrders', ['_id' => $po['_id'], 'tenantId' => $tid, 'status' => $po['status']], [
                '$set' => ['items' => $po['items'], 'status' => $complete ? 'received' : 'partially_received', 'updatedAt' => Database::now()],
                '$push' => ['receipts' => ['number' => $grn, 'date' => $when, 'receivedBy' => TenantContext::userId(), 'journalEntryId' => $je, 'notes' => $notes, 'lines' => $rLines]],
            ]);
            if ($u['matched'] === 0) {
                throw HttpException::conflict('The purchase order changed meanwhile. Reload and try again.');
            }
            ActivityLogger::log('procurement.received', "$grn: goods received on {$po['number']} (" . number_format($value / 100, 2) . ')', 'purchase_order', $po['_id']);
            Notifier::toPermission('procurement.payments', 'goods_received', "Goods received: {$po['number']}",
                "$grn from {$po['supplier']['name']} is ready to be invoiced.", '/procurement/orders/' . $po['_id'], TenantContext::userId());
            return $grn;
        });
        return $r;
    }

    /** Value received on a PO that is not yet covered by a (non-void) supplier invoice, in cents. */
    public static function uninvoiced(array $po): int
    {
        $received = 0;
        foreach ($po['receipts'] ?? [] as $rc) {
            foreach ($rc['lines'] as $l) {
                $received += Database::cents($l['unitCost']) * (int)$l['qty'];
            }
        }
        $inv = self::db()->aggregate('supplierInvoices', [
            ['$match' => ['tenantId' => $po['tenantId'], 'purchaseOrderId' => $po['_id'], 'status' => 'open']],
            ['$group' => ['_id' => null, 's' => ['$sum' => '$subtotal']]],
        ]);
        return $received - Database::cents($inv[0]['s'] ?? 0);
    }

    public static function invoice(array $po, string $invoiceNumber, string $date): array
    {
        $tid = TenantContext::requireTenantId();
        return self::db()->transaction(function (Database $db) use ($po, $invoiceNumber, $date, $tid) {
            $po = $db->findOne('purchaseOrders', ['_id' => $po['_id'], 'tenantId' => $tid]);
            $sub = self::uninvoiced($po);
            if ($sub <= 0) {
                throw HttpException::conflict('Everything received on this order is already invoiced. Receive goods first.');
            }
            $tax = (int)round($sub * (float)$po['taxRate'] / 100);
            $sup = $db->findOne('suppliers', ['_id' => $po['supplier']['_id'], 'tenantId' => $tid]);
            $due = date('Y-m-d', strtotime("$date +" . (int)($sup['paymentTermsDays'] ?? 30) . ' days'));
            $id = new \MongoDB\BSON\ObjectId();
            $je = Ledger::post(Database::date("$date 12:00:00"), "Supplier invoice $invoiceNumber ({$po['number']})", 'supplier_invoice',
                [['GRNI', $sub, 0], ['TAX_RECEIVABLE', $tax, 0], ['AP', 0, $sub + $tax]], ['id' => $id, 'number' => $invoiceNumber, 'party' => $po['supplier']['name']]);
            try {
                $db->insertOne('supplierInvoices', ['_id' => $id, 'tenantId' => $tid, 'purchaseOrderId' => $po['_id'],
                    'supplier' => ['_id' => $po['supplier']['_id'], 'name' => $po['supplier']['name']], 'invoiceNumber' => $invoiceNumber,
                    'date' => Database::day($date), 'dueDate' => Database::day($due), 'subtotal' => Database::money($sub), 'tax' => Database::money($tax),
                    'total' => Database::money($sub + $tax), 'amountPaid' => Database::money(0), 'balance' => Database::money($sub + $tax),
                    'status' => 'open', 'journalEntryId' => $je, 'payments' => [], 'createdBy' => TenantContext::userId(), 'createdAt' => Database::now()]);
            } catch (\App\Core\DbException $e) {
                if ($e->isDuplicate()) {
                    throw ValidationException::field('invoice_number', 'This supplier invoice number is already recorded.');
                }
                throw $e;
            }
            ActivityLogger::log('procurement.invoiced', "Supplier invoice $invoiceNumber for {$po['number']} recorded (" . number_format(($sub + $tax) / 100, 2) . ')', 'supplier_invoice', $id);
            return ['id' => $id, 'total' => $sub + $tax];
        });
    }

    public static function pay(array $inv, int $amount, string $method, string $date, ?string $reference): string
    {
        $tid = TenantContext::requireTenantId();
        return self::db()->transaction(function (Database $db) use ($inv, $amount, $method, $date, $reference, $tid) {
            $si = $db->findOne('supplierInvoices', ['_id' => $inv['_id'], 'tenantId' => $tid, 'status' => 'open'])
                ?? throw HttpException::conflict('This invoice is not open.');
            $balance = Database::cents($si['balance']);
            if ($amount <= 0 || $amount > $balance) {
                throw ValidationException::field('amount', 'The amount must be between 0.01 and the open balance ' . number_format($balance / 100, 2) . '.');
            }
            $acct = Ledger::forMethod($method);
            $no = $db->nextNumber($tid, 'SP');
            $when = Database::date("$date " . date('H:i:s'));
            $je = Ledger::post($when, "Payment $no to {$si['supplier']['name']} ({$si['invoiceNumber']})", 'supplier_payment',
                [['AP', $amount, 0], [$acct, 0, $amount]], ['id' => $si['_id'], 'number' => $no, 'party' => $si['supplier']['name'], 'reference' => $reference]);
            $r = $db->updateOne('supplierInvoices', ['_id' => $si['_id'], 'tenantId' => $tid, 'balance' => $si['balance']], [
                '$push' => ['payments' => ['number' => $no, 'date' => $when, 'amount' => Database::money($amount), 'method' => $method, 'reference' => $reference,
                                           'accountId' => $acct['_id'], 'journalEntryId' => $je]],
                '$set' => ['amountPaid' => Database::money(Database::cents($si['amountPaid']) + $amount), 'balance' => Database::money($balance - $amount), 'updatedAt' => Database::now()],
            ]);
            if ($r['matched'] === 0) {
                throw HttpException::conflict('The invoice was paid by someone else at the same time. Reload and try again.');
            }
            ActivityLogger::log('procurement.payment', "Payment $no: " . number_format($amount / 100, 2) . " to {$si['supplier']['name']}", 'supplier_invoice', $si['_id']);
            return $no;
        });
    }
}
