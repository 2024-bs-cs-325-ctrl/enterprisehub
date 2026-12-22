<?php
declare(strict_types=1);

namespace App\Services\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use App\Services\ActivityLogger;
use MongoDB\BSON\ObjectId;

/**
 * Sales order life cycle:
 *   draft ──confirm──▶ confirmed ──deliver──▶ delivered
 *     │                    │
 *     └──cancel──▶ cancelled ◀──cancel (no payments yet: stock returned, invoice voided, journal reversed)
 *
 * confirm() is ONE multi-document transaction: conditional stock decrements,
 * stock movements, the invoice (embedded) and the journal entry
 * (AR / Sales / Tax payable + COGS / Inventory). Any failure — e.g. one line
 * short of stock — rolls back everything.
 */
final class Sales
{
    public const TERMS_DAYS = 30;

    private static function db(): Database
    {
        return Database::instance();
    }

    /** Build items + totals from validated input lines (prices are snapshots of the product). */
    public static function build(array $lines, ?float $taxRate = null): array
    {
        $items = [];
        $sub = 0;
        $seen = [];
        foreach ($lines as $i => $l) {
            $p = Stock::product($l['product_id'], "items.$i.product_id");
            if (!$p['isActive']) {
                throw ValidationException::field("items.$i.product_id", "{$p['sku']} is inactive.");
            }
            if (isset($seen[(string)$p['_id']])) {
                throw ValidationException::field("items.$i.product_id", "{$p['sku']} appears twice; change the quantity instead.");
            }
            $seen[(string)$p['_id']] = true;
            $price = isset($l['unit_price']) && $l['unit_price'] !== '' && $l['unit_price'] !== null ? Database::cents($l['unit_price']) : Database::cents($p['salePrice']);
            $disc = (float)($l['discount_pct'] ?? 0);
            $total = (int)round($l['qty'] * $price * (100 - $disc) / 100);
            $sub += $total;
            $items[] = ['productId' => $p['_id'], 'sku' => $p['sku'], 'name' => $p['name'], 'qty' => (int)$l['qty'], 'unitPrice' => Database::money($price),
                        'discountPct' => fmod($disc, 1.0) === 0.0 ? (int)$disc : $disc, 'lineTotal' => Database::money($total), 'unitCost' => null];
        }
        $rate = $taxRate ?? (float)TenantContext::setting('salesTaxRate', 0);
        $tax = (int)round($sub * $rate / 100);
        return [$items, ['subtotal' => Database::money($sub), 'tax' => Database::money($tax), 'total' => Database::money($sub + $tax), 'cost' => Database::money(0)],
                fmod($rate, 1.0) === 0.0 ? (int)$rate : $rate];
    }

    public static function customer(string $id): array
    {
        $oid = Database::id($id);
        $c = $oid ? self::db()->findOne('customers', ['_id' => $oid, 'tenantId' => TenantContext::requireTenantId()]) : null;
        if (!$c || !$c['isActive']) {
            throw ValidationException::field('customer_id', 'The selected customer is invalid or inactive.');
        }
        return $c;
    }

    /** Receivable of a customer: open balances of issued invoices. */
    public static function outstanding(ObjectId $customerId): int
    {
        $r = self::db()->aggregate('salesOrders', [
            ['$match' => ['tenantId' => TenantContext::requireTenantId(), 'customer._id' => $customerId, 'invoice.status' => 'issued', 'invoice.balance' => ['$gt' => Database::money(0)]]],
            ['$group' => ['_id' => null, 'b' => ['$sum' => '$invoice.balance']]],
        ]);
        return Database::cents($r[0]['b'] ?? 0);
    }

    public static function confirm(array $order): array
    {
        $tid = TenantContext::requireTenantId();
        $r = self::db()->transaction(function (Database $db) use ($order, $tid) {
            $so = $db->findOne('salesOrders', ['_id' => $order['_id'], 'tenantId' => $tid, 'status' => 'draft'])
                ?? throw HttpException::conflict('Only a draft order can be confirmed.');
            $cust = $db->findOne('customers', ['_id' => $so['customer']['_id'], 'tenantId' => $tid]);
            $total = Database::cents($so['totals']['total']);
            $limit = Database::cents($cust['creditLimit'] ?? 0);
            if ($limit > 0 && ($open = self::outstanding($cust['_id'])) + $total > $limit) {
                throw HttpException::conflict(sprintf('Credit limit exceeded: %s open + %s this order > limit %s.',
                    number_format($open / 100, 2), number_format($total / 100, 2), number_format($limit / 100, 2)));
            }
            $ref = ['type' => 'sales_order', 'id' => $so['_id'], 'number' => $so['number']];
            $cost = 0;
            foreach ($so['items'] as $i => $it) {
                $p = $db->findOne('products', ['_id' => $it['productId'], 'tenantId' => $tid]) ?? throw HttpException::conflict("Product {$it['sku']} no longer exists.");
                $unit = Stock::issue($p, $so['warehouseId'], (int)$it['qty'], 'sale', $ref);   // conditional: never below zero
                $so['items'][$i]['unitCost'] = Database::money($unit);
                $cost += $unit * (int)$it['qty'];
            }
            $sub = Database::cents($so['totals']['subtotal']);
            $tax = Database::cents($so['totals']['tax']);
            $invNo = $db->nextNumber($tid, 'INV');
            $now = Database::now();
            $je = Ledger::post($now, "Sales invoice $invNo — {$so['customer']['name']}", 'sale', [
                ['AR', $total, 0], ['SALES', 0, $sub], ['TAX_PAYABLE', 0, $tax], ['COGS', $cost, 0], ['INVENTORY', 0, $cost],
            ], ['id' => $so['_id'], 'number' => $invNo, 'party' => $so['customer']['name']]);
            $due = Database::date(date('Y-m-d', strtotime('+' . self::TERMS_DAYS . ' days')) . ' 23:59:59');
            $u = $db->updateOne('salesOrders', ['_id' => $so['_id'], 'tenantId' => $tid, 'status' => 'draft'], ['$set' => [
                'status' => 'confirmed', 'items' => $so['items'], 'totals.cost' => Database::money($cost),
                'confirmedBy' => TenantContext::userId(), 'confirmedAt' => $now, 'updatedAt' => $now,
                'invoice' => ['number' => $invNo, 'date' => $now, 'dueDate' => $due, 'subtotal' => $so['totals']['subtotal'], 'tax' => $so['totals']['tax'],
                              'total' => $so['totals']['total'], 'amountPaid' => Database::money(0), 'balance' => $so['totals']['total'],
                              'status' => 'issued', 'journalEntryId' => $je, 'payments' => []],
            ]]);
            if ($u['matched'] === 0) {
                throw HttpException::conflict('The order was changed meanwhile. Reload and try again.');
            }
            ActivityLogger::log('sales.confirmed', "Order {$so['number']} confirmed; invoice $invNo issued (" . number_format($total / 100, 2) . ')', 'sales_order', $so['_id']);
            return ['invoice' => $invNo, 'warehouse' => $so['warehouseId'], 'products' => array_column($so['items'], 'productId')];
        });
        Stock::checkLow($r['products'], $r['warehouse']);
        return $r;
    }

    public static function cancel(array $order, string $reason): void
    {
        $tid = TenantContext::requireTenantId();
        self::db()->transaction(function (Database $db) use ($order, $reason, $tid) {
            $so = $db->findOne('salesOrders', ['_id' => $order['_id'], 'tenantId' => $tid]);
            if ($so['status'] === 'draft') {
                $db->updateOne('salesOrders', ['_id' => $so['_id'], 'tenantId' => $tid, 'status' => 'draft'],
                    ['$set' => ['status' => 'cancelled', 'notes' => mb_substr(trim(($so['notes'] ?? '') . " Cancelled: $reason"), 0, 500), 'updatedAt' => Database::now()]]);
                ActivityLogger::log('sales.cancelled', "Draft order {$so['number']} cancelled: $reason", 'sales_order', $so['_id']);
                return;
            }
            if ($so['status'] !== 'confirmed') {
                throw HttpException::conflict('Only draft or confirmed (not yet delivered) orders can be cancelled.');
            }
            if (Database::cents($so['invoice']['amountPaid']) > 0) {
                throw HttpException::conflict('Payments were received on this invoice; refund them before cancelling.');
            }
            $ref = ['type' => 'sales_order', 'id' => $so['_id'], 'number' => $so['number']];
            foreach ($so['items'] as $it) {
                $p = $db->findOne('products', ['_id' => $it['productId'], 'tenantId' => $tid]);
                Stock::receive($p, $so['warehouseId'], (int)$it['qty'], Database::cents($it['unitCost'] ?? $p['avgCost']), 'adjustment_in', $ref, 'order_cancelled');
            }
            self::reverse($so['invoice']['journalEntryId'], "Cancellation of invoice {$so['invoice']['number']}");
            $u = $db->updateOne('salesOrders', ['_id' => $so['_id'], 'tenantId' => $tid, 'status' => 'confirmed', 'invoice.amountPaid' => Database::money(0)],
                ['$set' => ['status' => 'cancelled', 'invoice.status' => 'void', 'notes' => mb_substr(trim(($so['notes'] ?? '') . " Cancelled: $reason"), 0, 500), 'updatedAt' => Database::now()]]);
            if ($u['matched'] === 0) {
                throw HttpException::conflict('The order was changed meanwhile. Reload and try again.');
            }
            ActivityLogger::log('sales.cancelled', "Order {$so['number']} cancelled, invoice {$so['invoice']['number']} voided: $reason", 'sales_order', $so['_id']);
        });
    }

    /** Post the mirror image of a journal entry (source "reversal"). The original stays for the audit trail. */
    public static function reverse(ObjectId $journalId, string $description): ObjectId
    {
        $je = self::db()->findOne('journalEntries', ['_id' => $journalId, 'tenantId' => TenantContext::requireTenantId()])
            ?? throw new HttpException(500, 'Original journal entry missing.');
        $lines = [];
        foreach ($je['lines'] as $l) {
            $acct = ['_id' => $l['accountId'], 'code' => $l['accountCode'], 'name' => $l['accountName']];
            $lines[] = [$acct, Database::cents($l['credit']), Database::cents($l['debit']), 'Reversal of ' . $je['number']];
        }
        return Ledger::post(Database::now(), $description, 'reversal', $lines, ['id' => $je['_id'], 'number' => $je['number'], 'party' => $je['party'] ?? null]);
    }

    /** Customer payment against an invoice; the balance read is re-checked on write (no lost update). */
    public static function pay(array $order, int $amount, string $method, string $date, ?string $reference): string
    {
        $tid = TenantContext::requireTenantId();
        return self::db()->transaction(function (Database $db) use ($order, $amount, $method, $date, $reference, $tid) {
            $so = $db->findOne('salesOrders', ['_id' => $order['_id'], 'tenantId' => $tid, 'invoice.status' => 'issued'])
                ?? throw HttpException::conflict('This order has no open invoice.');
            $balance = Database::cents($so['invoice']['balance']);
            if ($amount <= 0 || $amount > $balance) {
                throw ValidationException::field('amount', 'The amount must be between 0.01 and the open balance ' . number_format($balance / 100, 2) . '.');
            }
            $acct = Ledger::forMethod($method);
            $no = $db->nextNumber($tid, 'RCPT');
            $when = Database::date("$date " . date('H:i:s'));
            $je = Ledger::post($when, "Receipt $no from {$so['customer']['name']} ({$so['invoice']['number']})", 'customer_payment',
                [[$acct, $amount, 0], ['AR', 0, $amount]], ['id' => $so['_id'], 'number' => $no, 'party' => $so['customer']['name'], 'reference' => $reference]);
            $r = $db->updateOne('salesOrders', ['_id' => $so['_id'], 'tenantId' => $tid, 'invoice.balance' => $so['invoice']['balance']], [
                '$push' => ['invoice.payments' => ['number' => $no, 'date' => $when, 'amount' => Database::money($amount), 'method' => $method,
                                                   'reference' => $reference, 'accountId' => $acct['_id'], 'journalEntryId' => $je]],
                '$set' => ['invoice.amountPaid' => Database::money(Database::cents($so['invoice']['amountPaid']) + $amount),
                           'invoice.balance' => Database::money($balance - $amount), 'updatedAt' => Database::now()],
            ]);
            if ($r['matched'] === 0) {
                throw HttpException::conflict('The invoice was paid by someone else at the same time. Reload and try again.');
            }
            ActivityLogger::log('sales.payment', "Receipt $no: " . number_format($amount / 100, 2) . " from {$so['customer']['name']} for {$so['invoice']['number']}", 'sales_order', $so['_id']);
            return $no;
        });
    }
}
