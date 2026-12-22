<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\Unique;
use App\Core\ValidationException;
use App\Core\Validator;
use App\Services\ActivityLogger;
use App\Services\Erp\Audit;
use App\Services\Erp\Ledger;
use App\Services\Erp\Stock;
use MongoDB\BSON\ObjectId;

/** Inventory (Phase 8): categories (tree), warehouses, products, stock movements, adjustments, transfers. */
final class InventoryController
{
    use Concerns;

    // ============================================================== categories
    /** Tree pattern: each category stores its ancestors and materialised path. */
    public function categories(Request $req): Response
    {
        $rows = $this->db()->aggregate('categories', [
            ['$match' => ['tenantId' => $this->tid()]], ['$sort' => ['path' => 1]],
            ['$lookup' => ['from' => 'products', 'let' => ['c' => '$_id'], 'as' => 'p', 'pipeline' => [
                ['$match' => ['$expr' => ['$and' => [['$eq' => ['$tenantId', $this->tid()]], ['$eq' => ['$categoryId', '$$c']]]]]], ['$count' => 'n']]]],
            ['$set' => ['products' => ['$ifNull' => [['$first' => '$p.n'], 0]], 'depth' => ['$size' => '$ancestors']]], ['$project' => ['p' => 0]],
        ]);
        return Response::json(self::plain($rows));
    }

    public function saveCategory(Request $req): Response
    {
        $id = $req->param('id');
        $old = $id ? $this->doc('categories', $id, 'Category') : null;
        $d = Validator::make($req->body(), ['name' => ['required', 'string', 'max:100', 'regex:/^[^\/]+$/'], 'parent_id' => 'nullable|exists:categories', 'description' => 'nullable|string|max:255']);
        $parent = !empty($d['parent_id']) ? $this->doc('categories', $d['parent_id'], 'Parent category') : null;
        $ancestors = $parent ? array_merge($parent['ancestors'], [$parent['_id']]) : [];
        $path = ($parent ? $parent['path'] . '/' : '') . $d['name'];
        $map = ['uq_tenant_name' => ['name', 'A category with this name already exists.']];
        if (!$old) {
            $nid = Unique::guard(fn() => $this->db()->insertOne('categories', ['tenantId' => $this->tid(), 'name' => $d['name'], 'parentId' => $parent['_id'] ?? null,
                'ancestors' => $ancestors, 'path' => $path, 'description' => $d['description'] ?? null, 'createdAt' => Database::now()]), $map);
            ActivityLogger::log('category.created', "Category $path created", 'category', $nid);
            return Response::json(['id' => (string)$nid], 'Category created.', 201);
        }
        $parentChanged = (string)($old['parentId'] ?? '') !== (string)($parent['_id'] ?? '');
        if ($parent && in_array((string)$old['_id'], array_map('strval', $ancestors), true) || ($parent && (string)$parent['_id'] === (string)$old['_id'])) {
            throw ValidationException::field('parent_id', 'A category cannot be moved under itself or one of its sub-categories.');
        }
        $this->db()->transaction(function (Database $db) use ($old, $d, $parent, $ancestors, $path, $map, $parentChanged) {
            Unique::guard(fn() => $db->updateOne('categories', ['_id' => $old['_id'], 'tenantId' => $this->tid()], ['$set' => [
                'name' => $d['name'], 'parentId' => $parent['_id'] ?? null, 'ancestors' => $ancestors, 'path' => $path,
                'description' => $d['description'] ?? null, 'updatedAt' => Database::now()]]), $map);
            // sub-tree: new path prefix (pipeline update) and, if moved, new ancestor prefix
            $len = mb_strlen($old['path']);
            $set = ['path' => ['$concat' => [$path, ['$substrCP' => ['$path', $len, 2000]]]]];
            if ($parentChanged) {
                $set['ancestors'] = ['$concatArrays' => [array_merge($ancestors, [$old['_id']]),
                    ['$slice' => ['$ancestors', count($old['ancestors']) + 1, 100]]]];
            }
            $db->updateMany('categories', ['tenantId' => $this->tid(), 'ancestors' => $old['_id']], [['$set' => $set]]);
        });
        ActivityLogger::log('category.updated', "Category {$old['path']} → $path", 'category', $old['_id']);
        return Response::json(null, 'Category saved.');
    }

    public function deleteCategory(Request $req): Response
    {
        $c = $this->doc('categories', $req->param('id'), 'Category');
        if ($this->db()->exists('categories', ['tenantId' => $this->tid(), 'parentId' => $c['_id']])) {
            throw HttpException::conflict('Delete or move its sub-categories first.');
        }
        if ($this->db()->exists('products', ['tenantId' => $this->tid(), 'categoryId' => $c['_id']])) {
            throw HttpException::conflict('Products use this category. Move them first.');
        }
        $this->db()->deleteOne('categories', ['_id' => $c['_id'], 'tenantId' => $this->tid()]);
        ActivityLogger::log('category.deleted', "Category {$c['path']} deleted", 'category', $c['_id']);
        return Response::json(null, 'Category deleted.');
    }

    // ============================================================== warehouses
    public function warehouses(Request $req): Response
    {
        $rows = $this->db()->aggregate('warehouses', [
            ['$match' => ['tenantId' => $this->tid()]], ['$sort' => ['code' => 1]],
            ['$lookup' => ['from' => 'products', 'let' => ['w' => '$_id'], 'as' => 's', 'pipeline' => [
                ['$match' => ['$expr' => ['$eq' => ['$tenantId', $this->tid()]]]], ['$unwind' => '$stock'],
                ['$match' => ['$expr' => ['$eq' => ['$stock.warehouseId', '$$w']]]],
                ['$group' => ['_id' => null, 'units' => ['$sum' => '$stock.qty'], 'value' => ['$sum' => ['$multiply' => ['$stock.qty', '$avgCost']]],
                              'products' => ['$sum' => ['$cond' => [['$gt' => ['$stock.qty', 0]], 1, 0]]]]]]]],
            ['$lookup' => ['from' => 'employees', 'localField' => 'managerId', 'foreignField' => '_id', 'as' => 'm',
                           'pipeline' => [['$project' => ['name' => ['$concat' => ['$firstName', ' ', '$lastName']]]]]]],
            ['$set' => ['units' => ['$ifNull' => [['$first' => '$s.units'], 0]], 'value' => ['$round' => [['$ifNull' => [['$first' => '$s.value'], 0]], 2]],
                        'products' => ['$ifNull' => [['$first' => '$s.products'], 0]], 'manager' => ['$first' => '$m.name']]],
            ['$project' => ['s' => 0, 'm' => 0]],
        ]);
        return Response::json(self::plain($rows));
    }

    public function saveWarehouse(Request $req): Response
    {
        $id = $req->param('id');
        $old = $id ? $this->doc('warehouses', $id, 'Warehouse') : null;
        $d = Validator::make($req->body(), ['code' => ['required', 'regex:/^[A-Z0-9_-]{1,20}$/'], 'name' => 'required|string|max:100',
            'address' => 'nullable|string|max:255', 'manager_id' => 'nullable|exists:employees', 'is_active' => 'boolean'], ['manager_id' => 'manager']);
        $active = (bool)($d['is_active'] ?? !$old);
        $doc = ['code' => $d['code'], 'name' => $d['name'], 'address' => $d['address'] ?? null, 'managerId' => Database::id($d['manager_id'] ?? null), 'isActive' => $active];
        $map = ['uq_tenant_code' => ['code', 'This warehouse code is already used.'], 'uq_tenant_name' => ['name', 'A warehouse with this name exists.']];
        return $this->db()->transaction(function (Database $db) use ($old, $doc, $active, $map) {
            if ($active && (!$old || !$old['isActive'])
                && $db->count('warehouses', ['tenantId' => $this->tid(), 'isActive' => true]) >= $this->limit('warehouses')) {
                throw HttpException::conflict("Your plan allows {$this->limit('warehouses')} active warehouses.");
            }
            if ($old && !$active && $old['isActive']
                && $db->exists('products', ['tenantId' => $this->tid(), 'stock' => ['$elemMatch' => ['warehouseId' => $old['_id'], 'qty' => ['$gt' => 0]]]])) {
                throw ValidationException::field('is_active', 'The warehouse still holds stock. Transfer it out before deactivating.');
            }
            if ($old) {
                Unique::guard(fn() => $db->updateOne('warehouses', ['_id' => $old['_id'], 'tenantId' => $this->tid()], ['$set' => $doc + ['updatedAt' => Database::now()]]), $map);
                ActivityLogger::log('warehouse.updated', "Warehouse {$doc['code']} updated", 'warehouse', $old['_id']);
                return Response::json(null, 'Warehouse saved.');
            }
            $nid = Unique::guard(fn() => $db->insertOne('warehouses', $doc + ['tenantId' => $this->tid(), 'createdAt' => Database::now()]), $map);
            ActivityLogger::log('warehouse.created', "Warehouse {$doc['code']} {$doc['name']} created", 'warehouse', $nid);
            return Response::json(['id' => (string)$nid], 'Warehouse created.', 201);
        });
    }

    // ================================================================ products
    public function products(Request $req): Response
    {
        $m = [];
        if ($c = Database::id($this->filter($req, 'category'))) {
            $m['$or'] = [['categoryId' => $c], ['categoryId' => ['$in' => array_column(
                $this->db()->find('categories', ['tenantId' => $this->tid(), 'ancestors' => $c], ['projection' => ['_id' => 1]]), '_id')]]];
        }
        if (($a = $this->filter($req, 'active')) !== null) {
            $m['isActive'] = $a === '1';
        }
        $wh = Database::id($this->filter($req, 'warehouse'));
        if ($wh) {
            $m['stock.warehouseId'] = $wh;
        }
        $extra = [
            ['$lookup' => ['from' => 'categories', 'localField' => 'categoryId', 'foreignField' => '_id', 'as' => 'c', 'pipeline' => [['$project' => ['path' => 1]]]]],
            ['$set' => ['category' => ['$first' => '$c.path'],
                        'qty' => $wh ? ['$sum' => ['$map' => ['input' => ['$filter' => ['input' => '$stock', 'cond' => ['$eq' => ['$$this.warehouseId', $wh]]]], 'in' => '$$this.qty']]] : '$totalQty']],
            ['$set' => ['low' => ['$lte' => ['$qty', '$reorderLevel']]]],
            ['$project' => ['sku' => 1, 'name' => 1, 'unit' => 1, 'salePrice' => 1, 'avgCost' => 1, 'reorderLevel' => 1, 'isActive' => 1, 'category' => 1, 'qty' => 1, 'low' => 1, 'barcode' => 1]],
        ];
        if ($this->filter($req, 'low') === '1') {
            $m['$expr'] = $wh
                ? ['$lte' => [['$sum' => ['$map' => ['input' => ['$filter' => ['input' => '$stock', 'cond' => ['$eq' => ['$$this.warehouseId', $wh]]]], 'in' => '$$this.qty']]], '$reorderLevel']]
                : ['$lte' => ['$totalQty', '$reorderLevel']];
        }
        return $this->search('sku', 'name', 'barcode')->paged($req, 'products',
            ['sku' => 'sku', 'name' => 'name', 'price' => 'salePrice', 'qty' => 'totalQty', 'cost' => 'avgCost'], 'sku', 'asc', $m, $extra);
    }

    public function product(Request $req): Response
    {
        $p = $this->doc('products', $req->param('id'), 'Product');
        $db = $this->db();
        $whs = $db->find('warehouses', ['tenantId' => $this->tid()], ['projection' => ['code' => 1, 'name' => 1, 'isActive' => 1]]);
        $names = [];
        foreach ($whs as $w) {
            $names[(string)$w['_id']] = $w;
        }
        $stock = array_map(fn($s) => ['warehouseId' => (string)$s['warehouseId'], 'warehouse' => $names[(string)$s['warehouseId']]['name'] ?? '?',
            'code' => $names[(string)$s['warehouseId']]['code'] ?? '', 'qty' => $s['qty']], $p['stock']);
        $moves = $db->find('stockMovements', ['tenantId' => $this->tid(), 'productId' => $p['_id']], ['sort' => ['createdAt' => -1], 'limit' => 25]);
        foreach ($moves as &$mv) {
            $mv['warehouse'] = $names[(string)$mv['warehouseId']]['code'] ?? '';
        }
        unset($mv);
        $since = Database::date(date('Y-m-01', strtotime('-5 months')));
        $sales = $db->aggregate('stockMovements', [
            ['$match' => ['tenantId' => $this->tid(), 'productId' => $p['_id'], 'type' => 'sale', 'createdAt' => ['$gte' => $since]]],
            ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$createdAt', 'timezone' => date_default_timezone_get()]], 'qty' => ['$sum' => '$qty']]],
            ['$sort' => ['_id' => 1]],
        ]);
        $cat = $p['categoryId'] ? $db->findById('categories', $p['categoryId'], [], ['projection' => ['path' => 1]]) : null;
        return Response::json(self::plain(['product' => $p, 'category' => $cat['path'] ?? null, 'stock' => $stock, 'movements' => $moves, 'monthlySales' => $sales]));
    }

    private function productRules(): array
    {
        return ['sku' => ['required', 'regex:/^[A-Za-z0-9._-]{1,40}$/'], 'barcode' => 'nullable|string|max:40', 'name' => 'required|string|max:150',
                'description' => 'nullable|string|max:2000', 'category_id' => 'nullable|exists:categories', 'unit' => 'required|string|max:20',
                'sale_price' => 'required|decimal|min:0|max:1000000000', 'reorder_level' => 'required|integer|min:0|max:1000000', 'is_active' => 'boolean'];
    }

    private const PRODUCT_UNIQUE = ['uq_tenant_sku' => ['sku', 'This SKU is already used.'], 'uq_tenant_barcode' => ['barcode', 'Another product has this barcode.']];

    public function createProduct(Request $req): Response
    {
        $d = Validator::make($req->body(), $this->productRules(), ['sale_price' => 'sale price', 'reorder_level' => 'reorder level', 'category_id' => 'category']);
        $opening = $req->input('opening') ? Validator::rows($req->input('opening'), 'opening',
            ['warehouse_id' => 'required|string|max:24', 'qty' => 'required|integer|min:1|max:10000000', 'unit_cost' => 'required|decimal|min:0|max:1000000000'], 1, 50,
            ['unit_cost' => 'unit cost']) : [];
        $id = $this->db()->transaction(function (Database $db) use ($d, $opening) {
            $doc = ['tenantId' => $this->tid(), 'sku' => $d['sku'], 'barcode' => ($d['barcode'] ?? null) ?: null, 'name' => $d['name'],
                    'description' => $d['description'] ?? null, 'categoryId' => Database::id($d['category_id'] ?? null), 'unit' => $d['unit'],
                    'salePrice' => self::money($d['sale_price']), 'avgCost' => Database::money(0), 'reorderLevel' => $d['reorder_level'],
                    'isActive' => (bool)($d['is_active'] ?? true), 'stock' => [], 'totalQty' => 0, 'createdAt' => Database::now()];
            $id = Unique::guard(fn() => $db->insertOne('products', $doc), self::PRODUCT_UNIQUE);
            $value = 0;
            $seen = [];
            foreach ($opening as $i => $o) {
                $w = Stock::warehouse($o['warehouse_id'], "opening.$i.warehouse_id");
                if (isset($seen[(string)$w['_id']])) {
                    throw ValidationException::field("opening.$i.warehouse_id", 'Each warehouse can appear once.');
                }
                $seen[(string)$w['_id']] = true;
                $cost = Database::cents($o['unit_cost']);
                Stock::receive(['_id' => $id, 'tenantId' => $this->tid()], $w['_id'], $o['qty'], $cost, 'opening', ['type' => 'opening', 'id' => null, 'number' => 'OPENING'], 'opening');
                $value += $cost * $o['qty'];
            }
            if ($value > 0) {
                Ledger::post(Database::now(), "Opening stock {$d['sku']}", 'opening', [['INVENTORY', $value, 0], ['CAPITAL', 0, $value]], ['id' => $id, 'number' => $d['sku']]);
            }
            ActivityLogger::log('product.created', "Product {$d['sku']} {$d['name']} created", 'product', $id);
            return $id;
        });
        return Response::json(['id' => (string)$id], 'Product created.', 201);
    }

    public function updateProduct(Request $req): Response
    {
        $p = $this->doc('products', $req->param('id'), 'Product');
        $d = Validator::make($req->body(), $this->productRules(), ['sale_price' => 'sale price', 'reorder_level' => 'reorder level', 'category_id' => 'category']);
        $set = ['sku' => $d['sku'], 'barcode' => ($d['barcode'] ?? null) ?: null, 'name' => $d['name'], 'description' => $d['description'] ?? null,
                'categoryId' => Database::id($d['category_id'] ?? null), 'unit' => $d['unit'], 'salePrice' => self::money($d['sale_price']),
                'reorderLevel' => $d['reorder_level'], 'isActive' => (bool)($d['is_active'] ?? false), 'updatedAt' => Database::now()];
        if ($set['sku'] !== $p['sku'] && $this->db()->exists('stockMovements', ['tenantId' => $this->tid(), 'productId' => $p['_id'], 'type' => ['$ne' => 'opening']])) {
            throw ValidationException::field('sku', 'The SKU of a product with transactions cannot be changed.');
        }
        Unique::guard(fn() => $this->db()->updateOne('products', ['_id' => $p['_id'], 'tenantId' => $this->tid()], ['$set' => $set]), self::PRODUCT_UNIQUE);
        Audit::record('products', $p['_id'], 'update', array_diff_key($p, ['stock' => 1]), $set + $p);
        ActivityLogger::log('product.updated', "Product {$d['sku']} updated", 'product', $p['_id']);
        return Response::json(null, 'Product saved.');
    }

    // =============================================================== movements
    public function movements(Request $req): Response
    {
        $m = [];
        if ($p = Database::id($this->filter($req, 'product'))) {
            $m['productId'] = $p;
        }
        if ($w = Database::id($this->filter($req, 'warehouse'))) {
            $m['warehouseId'] = $w;
        }
        $types = ['opening', 'purchase_receipt', 'sale', 'transfer_in', 'transfer_out', 'adjustment_in', 'adjustment_out'];
        if (($t = $this->filter($req, 'type')) && in_array($t, $types, true)) {
            $m['type'] = $t;
        }
        if ($r = (new ListQuery($req->query(), ['d' => 'createdAt'], 'd'))->range()) {
            $m['createdAt'] = $r;
        }
        return $this->paged($req, 'stockMovements', ['date' => 'createdAt'], 'date', 'desc', $m, [
            ['$lookup' => ['from' => 'products', 'localField' => 'productId', 'foreignField' => '_id', 'as' => 'p', 'pipeline' => [['$project' => ['sku' => 1, 'name' => 1]]]]],
            ['$lookup' => ['from' => 'warehouses', 'localField' => 'warehouseId', 'foreignField' => '_id', 'as' => 'w', 'pipeline' => [['$project' => ['code' => 1]]]]],
            ['$set' => ['product' => ['$first' => '$p'], 'warehouse' => ['$first' => '$w.code'], 'value' => ['$multiply' => ['$qtyChange', '$unitCost']]]],
            ['$project' => ['p' => 0, 'w' => 0]],
        ]);
    }

    /** Stock count correction / damage / write-off — posts the value difference to the ledger. */
    public function adjust(Request $req): Response
    {
        $d = Validator::make($req->body(), [
            'product_id' => 'required|string|max:24', 'warehouse_id' => 'required|string|max:24', 'direction' => 'required|in:in,out',
            'qty' => 'required|integer|min:1|max:10000000', 'reason' => 'required|in:count,damaged,expired,lost,found,other',
            'unit_cost' => 'nullable|decimal|min:0|max:1000000000', 'notes' => 'nullable|string|max:255',
        ]);
        $r = $this->db()->transaction(function () use ($d) {
            $p = Stock::product($d['product_id']);
            $w = Stock::warehouse($d['warehouse_id']);
            $no = $this->db()->nextNumber($this->tid(), 'ADJ');
            $ref = ['type' => 'stock_adjustment', 'id' => null, 'number' => $no];
            if ($d['direction'] === 'out') {
                $cost = Stock::issue($p, $w['_id'], $d['qty'], 'adjustment_out', $ref, $d['reason'], $d['notes'] ?? null);
                $value = $cost * $d['qty'];
                $lines = [['INV_LOSS', $value, 0], ['INVENTORY', 0, $value]];
            } else {
                $cost = ($d['unit_cost'] ?? '') !== '' ? Database::cents($d['unit_cost']) : Database::cents($p['avgCost']);
                Stock::receive($p, $w['_id'], $d['qty'], $cost, 'adjustment_in', $ref, $d['reason'], $d['notes'] ?? null);
                $value = $cost * $d['qty'];
                $lines = [['INVENTORY', $value, 0], ['INV_GAIN', 0, $value]];
            }
            if ($value > 0) {
                Ledger::post(Database::now(), "Stock adjustment $no — {$p['sku']} ({$d['reason']})", 'stock_adjustment', $lines, ['number' => $no]);
            }
            ActivityLogger::log('stock.adjusted', "$no: {$p['sku']} {$d['direction']} {$d['qty']} at {$w['code']} ({$d['reason']})", 'product', $p['_id']);
            return ['number' => $no, 'product' => $p, 'warehouse' => $w];
        });
        if ($d['direction'] === 'out') {
            Stock::checkLow([$r['product']['_id']], $r['warehouse']['_id']);
        }
        return Response::json(['number' => $r['number']], "Adjustment {$r['number']} recorded.", 201);
    }

    // =============================================================== transfers
    public function transfers(Request $req): Response
    {
        return $this->search('number', 'notes')->paged($req, 'stockTransfers', ['date' => 'date', 'number' => 'number'], 'date', 'desc', [], [
            ['$lookup' => ['from' => 'warehouses', 'localField' => 'fromWarehouseId', 'foreignField' => '_id', 'as' => 'f', 'pipeline' => [['$project' => ['code' => 1, 'name' => 1]]]]],
            ['$lookup' => ['from' => 'warehouses', 'localField' => 'toWarehouseId', 'foreignField' => '_id', 'as' => 't', 'pipeline' => [['$project' => ['code' => 1, 'name' => 1]]]]],
            ['$set' => ['from' => ['$first' => '$f.name'], 'to' => ['$first' => '$t.name'], 'lines' => ['$size' => '$items'], 'units' => ['$sum' => '$items.qty']]],
            ['$project' => ['f' => 0, 't' => 0]],
        ]);
    }

    public function createTransfer(Request $req): Response
    {
        $d = Validator::make($req->body(), ['from_warehouse_id' => 'required|string|max:24', 'to_warehouse_id' => 'required|string|max:24',
            'date' => 'required|date', 'notes' => 'nullable|string|max:255'], ['from_warehouse_id' => 'source warehouse', 'to_warehouse_id' => 'destination warehouse']);
        $items = Validator::rows($req->input('items'), 'items', ['product_id' => 'required|string|max:24', 'qty' => 'required|integer|min:1|max:10000000']);
        if ($d['from_warehouse_id'] === $d['to_warehouse_id']) {
            throw ValidationException::field('to_warehouse_id', 'Choose two different warehouses.');
        }
        if ($d['date'] > date('Y-m-d')) {
            throw ValidationException::field('date', 'The transfer date cannot be in the future.');
        }
        $r = $this->db()->transaction(function (Database $db) use ($d, $items) {
            $from = Stock::warehouse($d['from_warehouse_id'], 'from_warehouse_id');
            $to = Stock::warehouse($d['to_warehouse_id'], 'to_warehouse_id');
            $no = $db->nextNumber($this->tid(), 'TR');
            $tid = new ObjectId();
            $ref = ['type' => 'stock_transfer', 'id' => $tid, 'number' => $no];
            $lines = [];
            $seen = [];
            foreach ($items as $i => $it) {
                $p = Stock::product($it['product_id'], "items.$i.product_id");
                if (isset($seen[(string)$p['_id']])) {
                    throw ValidationException::field("items.$i.product_id", "{$p['sku']} appears twice.");
                }
                $seen[(string)$p['_id']] = true;
                $cost = Stock::issue($p, $from['_id'], $it['qty'], 'transfer_out', $ref);
                Stock::receive($p, $to['_id'], $it['qty'], $cost, 'transfer_in', $ref);
                $lines[] = ['productId' => $p['_id'], 'sku' => $p['sku'], 'name' => $p['name'], 'qty' => $it['qty']];
            }
            $db->insertOne('stockTransfers', ['_id' => $tid, 'tenantId' => $this->tid(), 'number' => $no, 'fromWarehouseId' => $from['_id'], 'toWarehouseId' => $to['_id'],
                'date' => Database::day($d['date']), 'notes' => $d['notes'] ?? null, 'status' => 'completed', 'items' => $lines,
                'createdBy' => \App\Core\TenantContext::userId(), 'completedBy' => \App\Core\TenantContext::userId(), 'completedAt' => Database::now(), 'createdAt' => Database::now()]);
            ActivityLogger::log('stock.transferred', "$no: " . count($lines) . " product(s) {$from['code']} → {$to['code']}", 'transfer', $tid);
            return ['number' => $no, 'from' => $from['_id'], 'ids' => array_map(fn($l) => $l['productId'], $lines)];
        });
        Stock::checkLow($r['ids'], $r['from']);
        return Response::json(['number' => $r['number']], "Transfer {$r['number']} completed.", 201);
    }

    // ================================================================ insights
    /** Stock valuation per warehouse and category (qty × moving-average cost). */
    public function valuation(Request $req): Response
    {
        $tid = $this->tid();
        $r = $this->db()->aggregate('products', [
            ['$match' => ['tenantId' => $tid]], ['$unwind' => '$stock'],
            ['$facet' => [
                'byWarehouse' => [
                    ['$group' => ['_id' => '$stock.warehouseId', 'units' => ['$sum' => '$stock.qty'], 'value' => ['$sum' => ['$multiply' => ['$stock.qty', '$avgCost']]]]],
                    ['$lookup' => ['from' => 'warehouses', 'localField' => '_id', 'foreignField' => '_id', 'as' => 'w']],
                    ['$project' => ['warehouse' => ['$first' => '$w.name'], 'units' => 1, 'value' => ['$round' => ['$value', 2]]]], ['$sort' => ['value' => -1]],
                ],
                'byCategory' => [
                    ['$group' => ['_id' => '$categoryId', 'units' => ['$sum' => '$stock.qty'], 'value' => ['$sum' => ['$multiply' => ['$stock.qty', '$avgCost']]]]],
                    ['$lookup' => ['from' => 'categories', 'localField' => '_id', 'foreignField' => '_id', 'as' => 'c']],
                    ['$project' => ['category' => ['$ifNull' => [['$first' => '$c.path'], 'Uncategorised']], 'units' => 1, 'value' => ['$round' => ['$value', 2]]]], ['$sort' => ['value' => -1]],
                ],
                'total' => [['$group' => ['_id' => null, 'units' => ['$sum' => '$stock.qty'], 'value' => ['$sum' => ['$multiply' => ['$stock.qty', '$avgCost']]]]]],
                'low' => [['$match' => ['$expr' => ['$lte' => ['$stock.qty', '$reorderLevel']]]], ['$count' => 'n']],
            ]],
        ])[0];
        $gl = $this->db()->aggregate('journalEntries', [
            ['$match' => ['tenantId' => $tid, 'status' => 'posted', 'lines.accountId' => Ledger::system('INVENTORY')['_id']]],
            ['$unwind' => '$lines'], ['$match' => ['lines.accountId' => Ledger::system('INVENTORY')['_id']]],
            ['$group' => ['_id' => null, 'b' => ['$sum' => ['$subtract' => ['$lines.debit', '$lines.credit']]]]],
        ]);
        return Response::json(self::plain($r + ['ledgerBalance' => $gl[0]['b'] ?? '0']));
    }
}
