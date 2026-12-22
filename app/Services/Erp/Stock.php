<?php
declare(strict_types=1);

namespace App\Services\Erp;

use App\Core\Database;
use App\Core\TenantContext;
use App\Core\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/**
 * Stock levels live embedded in each product (stock: [{warehouseId, qty}],
 * totalQty) and every change is also written to stockMovements (the ledger of
 * quantities). Call inside a transaction so both stay consistent.
 *
 *  - issue():   conditional decrement ($elemMatch qty >= n): stock can never
 *               go negative, even with concurrent orders.
 *  - receive(): increment + moving-average cost update.
 */
final class Stock
{
    private const OUT = ['sale', 'transfer_out', 'adjustment_out'];

    public static function product(ObjectId|string $id, string $field = 'product_id'): array
    {
        $oid = Database::id($id);
        $p = $oid ? Database::instance()->findOne('products', ['_id' => $oid, 'tenantId' => TenantContext::requireTenantId()]) : null;
        return $p ?? throw ValidationException::field($field, 'The selected product is invalid.');
    }

    public static function warehouse(ObjectId|string $id, string $field = 'warehouse_id'): array
    {
        $oid = Database::id($id);
        $w = $oid ? Database::instance()->findOne('warehouses', ['_id' => $oid, 'tenantId' => TenantContext::requireTenantId()]) : null;
        if (!$w || !$w['isActive']) {
            throw ValidationException::field($field, 'The selected warehouse is invalid or inactive.');
        }
        return $w;
    }

    /** Quantity of a product in one warehouse. */
    public static function qtyIn(array $product, ObjectId $warehouseId): int
    {
        foreach ($product['stock'] ?? [] as $s) {
            if ((string)$s['warehouseId'] === (string)$warehouseId) {
                return (int)$s['qty'];
            }
        }
        return 0;
    }

    /** Take stock out; returns the unit cost (cents) used. */
    public static function issue(array $product, ObjectId $warehouseId, int $qty, string $type, ?array $ref, ?string $reason = null, ?string $notes = null): int
    {
        $db = Database::instance();
        $r = $db->updateOne('products',
            ['_id' => $product['_id'], 'tenantId' => $product['tenantId'], 'stock' => ['$elemMatch' => ['warehouseId' => $warehouseId, 'qty' => ['$gte' => $qty]]]],
            ['$inc' => ['stock.$.qty' => -$qty, 'totalQty' => -$qty], '$set' => ['updatedAt' => Database::now()]]);
        if ($r['matched'] !== 1) {
            $fresh = $db->findById('products', $product['_id']);
            throw ValidationException::field('items', sprintf('Not enough stock of %s: %d available, %d requested.',
                $product['sku'], self::qtyIn($fresh ?? $product, $warehouseId), $qty));
        }
        $cost = Database::cents($product['avgCost']);
        self::movement($product, $warehouseId, $type, $qty, $cost, $ref, $reason, $notes);
        return $cost;
    }

    /** Put stock in; $unitCost (cents) updates the moving-average cost unless it is a transfer. */
    public static function receive(array $product, ObjectId $warehouseId, int $qty, int $unitCost, string $type, ?array $ref, ?string $reason = null, ?string $notes = null): void
    {
        $db = Database::instance();
        $fresh = $db->findById('products', $product['_id']);                 // read inside the transaction
        $total = (int)$fresh['totalQty'];
        // average kept to 4 decimals (1/100 of a cent) so Σ qty × avgCost stays within rounding of the Inventory account
        $avg4 = (int)round((float)(string)$fresh['avgCost'] * 10000);
        $newAvg4 = $type === 'transfer_in' || $total + $qty <= 0 ? $avg4
            : (int)round(($avg4 * max(0, $total) + $unitCost * 100 * $qty) / (max(0, $total) + $qty));
        $newAvg = new \MongoDB\BSON\Decimal128(sprintf('%d.%04d', intdiv($newAvg4, 10000), $newAvg4 % 10000));

        $has = false;
        foreach ($fresh['stock'] ?? [] as $s) {
            $has = $has || (string)$s['warehouseId'] === (string)$warehouseId;
        }
        if (!$has) {
            $db->updateOne('products', ['_id' => $product['_id'], 'stock.warehouseId' => ['$ne' => $warehouseId]],
                ['$push' => ['stock' => ['warehouseId' => $warehouseId, 'qty' => 0]]]);
        }
        $db->updateOne('products', ['_id' => $product['_id'], 'tenantId' => $product['tenantId']], [
            '$inc' => ['stock.$[s].qty' => $qty, 'totalQty' => $qty],
            '$set' => ['avgCost' => $newAvg, 'updatedAt' => Database::now()],
        ], ['arrayFilters' => [['s.warehouseId' => $warehouseId]]]);
        self::movement($fresh, $warehouseId, $type, $qty, $unitCost, $ref, $reason, $notes);
    }

    private static function movement(array $p, ObjectId $warehouseId, string $type, int $qty, int $unitCost, ?array $ref, ?string $reason, ?string $notes): void
    {
        $out = in_array($type, self::OUT, true);
        Database::instance()->insertOne('stockMovements', [
            'tenantId' => $p['tenantId'], 'productId' => $p['_id'], 'warehouseId' => $warehouseId, 'type' => $type,
            'qty' => $qty, 'qtyChange' => $out ? -$qty : $qty, 'unitCost' => Database::money($unitCost),
            'reason' => $reason, 'ref' => $ref, 'notes' => $notes, 'createdBy' => TenantContext::userId(), 'createdAt' => Database::now(),
        ]);
    }

    /** After stock went out: notify the stock managers if a level reached the reorder point. */
    public static function checkLow(array $productIds, ObjectId $warehouseId): void
    {
        if (!TenantContext::setting('lowStockAlerts', true)) {
            return;
        }
        $db = Database::instance();
        $wh = $db->findById('warehouses', $warehouseId, [], ['projection' => ['name' => 1]]);
        foreach ($db->find('products', ['_id' => ['$in' => $productIds], 'tenantId' => TenantContext::requireTenantId()]) as $p) {
            $q = self::qtyIn($p, $warehouseId);
            if ($q <= (float)(string)$p['reorderLevel']) {
                Notifier::toPermission('inventory.manage', 'low_stock', "Low stock: {$p['sku']}",
                    "{$p['name']} has $q {$p['unit']} left in " . ($wh['name'] ?? 'a warehouse') . " (reorder level {$p['reorderLevel']}).", '/inventory/products/' . $p['_id']);
            }
        }
    }

    public static function date(?string $ymd): UTCDateTime
    {
        return $ymd ? Database::date($ymd . ' ' . date('H:i:s')) : Database::now();
    }
}
