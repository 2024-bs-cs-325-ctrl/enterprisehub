<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use App\Services\ActivityLogger;
use App\Services\Erp\Ledger;

/**
 * Reports & analytics (Phase 11). Every report is an aggregation pipeline
 * over the tenant's data; the response holds chart series and named tables.
 *   GET /api/reports/{name}?from=&to=                → JSON
 *   GET /api/reports/{name}?format=csv&table=<key>   → CSV download (reports.export)
 */
final class ReportController
{
    use Concerns;

    private const REPORTS = [
        'sales'       => ['sales.view', 'reports.view'],
        'receivables' => ['sales.view', 'finance.view'],
        'inventory'   => ['inventory.view'],
        'purchasing'  => ['procurement.view'],
        'hr'          => ['hr.employees.view'],
        'finance'     => ['finance.view'],
    ];

    public function show(Request $req): Response
    {
        $name = (string)$req->param('name');
        if (!isset(self::REPORTS[$name])) {
            throw HttpException::notFound('Report');
        }
        if (!TenantContext::can('reports.view') || !TenantContext::canAny(...self::REPORTS[$name])) {
            throw HttpException::forbidden('You do not have access to this report.');
        }
        [$from, $to] = $this->period($req);
        $data = $this->$name($from, $to);
        $data['from'] = $from;
        $data['to'] = $to;

        if ($req->query('format') === 'csv') {
            if (!TenantContext::can('reports.export')) {
                throw HttpException::forbidden('You are not allowed to export reports.');
            }
            $key = (string)$req->query('table');
            $t = $data['tables'][$key] ?? throw HttpException::notFound('Table');
            ActivityLogger::log('report.exported', "Report $name/$key exported as CSV ($from – $to)");
            return Response::file(self::csv($t), 'text/csv; charset=utf-8', "$name-$key-$from-$to.csv");
        }
        return Response::json($data);
    }

    /** RFC 4180 CSV with a UTF-8 BOM (Excel); cells starting with = + - @ are prefixed to block formula injection. */
    private static function csv(array $table): string
    {
        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, array_column($table['columns'], 'label'), ',', '"', '');
        foreach ($table['rows'] as $row) {
            fputcsv($out, array_map(function ($c) use ($row) {
                $v = $row[$c['key']] ?? '';
                $v = is_array($v) ? implode(', ', $v) : (string)$v;
                return preg_match('/^[=+\-@\t\r]/', $v) && !is_numeric($v) ? "'" . $v : $v;
            }, $table['columns']), ',', '"', '');
        }
        rewind($out);
        return (string)stream_get_contents($out);
    }

    private function period(Request $req): array
    {
        $ok = fn($v) => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v);
        $from = $ok($req->query('from')) ? $req->query('from') : date('Y-m-01', strtotime('-11 months'));
        $to = $ok($req->query('to')) ? $req->query('to') : date('Y-m-d');
        if ($from > $to) {
            [$from, $to] = [$to, $from];
        }
        return [$from, $to];
    }

    private function range(string $from, string $to): array
    {
        return ['$gte' => Database::date("$from 00:00:00"), '$lte' => Database::date("$to 23:59:59")];
    }

    private static function table(array $columns, array $rows): array
    {
        return ['columns' => array_map(fn($k, $l) => ['key' => $k === '_id' ? 'id' : $k, 'label' => $l], array_keys($columns), $columns), 'rows' => Database::plain($rows)];
    }

    private function tz(): string
    {
        return date_default_timezone_get();
    }

    // =================================================================== sales
    private function sales(string $from, string $to): array
    {
        $tid = $this->tid();
        $match = ['tenantId' => $tid, 'status' => ['$in' => ['confirmed', 'delivered']], 'orderDate' => $this->range($from, $to)];
        $f = $this->db()->aggregate('salesOrders', [['$match' => $match], ['$facet' => [
            'monthly' => [
                ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$orderDate', 'timezone' => $this->tz()]],
                              'orders' => ['$sum' => 1], 'revenue' => ['$sum' => '$totals.subtotal'], 'cost' => ['$sum' => '$totals.cost'], 'tax' => ['$sum' => '$totals.tax']]],
                ['$set' => ['grossProfit' => ['$subtract' => ['$revenue', '$cost']],
                            'margin' => ['$cond' => [['$gt' => ['$revenue', 0]], ['$round' => [['$multiply' => [['$divide' => [['$subtract' => ['$revenue', '$cost']], '$revenue']], 100]], 1]], 0]]]],
                ['$setWindowFields' => ['sortBy' => ['_id' => 1], 'output' => [
                    'cumulative' => ['$sum' => '$revenue', 'window' => ['documents' => ['unbounded', 'current']]],
                    'movingAvg3' => ['$avg' => '$revenue', 'window' => ['documents' => [-2, 'current']]]]]],
                ['$set' => ['movingAvg3' => ['$round' => ['$movingAvg3', 2]]]],
            ],
            'products' => [
                ['$unwind' => '$items'],
                ['$group' => ['_id' => '$items.productId', 'sku' => ['$first' => '$items.sku'], 'name' => ['$first' => '$items.name'],
                              'qty' => ['$sum' => '$items.qty'], 'revenue' => ['$sum' => '$items.lineTotal'],
                              'cost' => ['$sum' => ['$multiply' => ['$items.qty', ['$ifNull' => ['$items.unitCost', 0]]]]]]],
                ['$set' => ['profit' => ['$subtract' => ['$revenue', '$cost']]]], ['$sort' => ['revenue' => -1]], ['$limit' => 20],
            ],
            'customers' => [
                ['$group' => ['_id' => '$customer._id', 'code' => ['$first' => '$customer.code'], 'name' => ['$first' => '$customer.name'],
                              'orders' => ['$sum' => 1], 'revenue' => ['$sum' => '$totals.subtotal'], 'last' => ['$max' => '$orderDate']]],
                ['$sort' => ['revenue' => -1]], ['$limit' => 20],
            ],
            'categories' => [
                ['$unwind' => '$items'],
                ['$lookup' => ['from' => 'products', 'localField' => 'items.productId', 'foreignField' => '_id', 'as' => 'p', 'pipeline' => [['$project' => ['categoryId' => 1]]]]],
                ['$lookup' => ['from' => 'categories', 'localField' => 'p.0.categoryId', 'foreignField' => '_id', 'as' => 'c', 'pipeline' => [['$project' => ['path' => 1, 'ancestors' => 1, 'name' => 1]]]]],
                ['$lookup' => ['from' => 'categories', 'localField' => 'c.0.ancestors.0', 'foreignField' => '_id', 'as' => 'root', 'pipeline' => [['$project' => ['name' => 1]]]]],
                ['$group' => ['_id' => ['$ifNull' => [['$first' => '$root.name'], ['$ifNull' => [['$first' => '$c.name'], 'Uncategorised']]]],
                              'revenue' => ['$sum' => '$items.lineTotal'], 'qty' => ['$sum' => '$items.qty']]],
                ['$sort' => ['revenue' => -1]],
            ],
            'warehouses' => [
                ['$group' => ['_id' => '$warehouseId', 'orders' => ['$sum' => 1], 'revenue' => ['$sum' => '$totals.subtotal']]],
                ['$lookup' => ['from' => 'warehouses', 'localField' => '_id', 'foreignField' => '_id', 'as' => 'w']],
                ['$project' => ['warehouse' => ['$first' => '$w.name'], 'orders' => 1, 'revenue' => 1]], ['$sort' => ['revenue' => -1]],
            ],
            'orderSize' => [
                ['$bucket' => ['groupBy' => '$totals.total', 'boundaries' => [0, 10000, 50000, 100000, 500000, 1000000], 'default' => '1M+',
                               'output' => ['orders' => ['$sum' => 1], 'revenue' => ['$sum' => '$totals.subtotal']]]],
            ],
            'kpi' => [['$group' => ['_id' => null, 'orders' => ['$sum' => 1], 'revenue' => ['$sum' => '$totals.subtotal'], 'cost' => ['$sum' => '$totals.cost'],
                                    'customers' => ['$addToSet' => '$customer._id'], 'avg' => ['$avg' => '$totals.total']]],
                      ['$project' => ['orders' => 1, 'revenue' => 1, 'cost' => 1, 'customers' => ['$size' => '$customers'], 'avg' => ['$round' => ['$avg', 2]]]]],
        ]]])[0];
        $k = Database::plain($f['kpi'][0] ?? ['orders' => 0, 'revenue' => '0', 'cost' => '0', 'customers' => 0, 'avg' => 0]);
        return [
            'kpis' => ['Orders' => $k['orders'], 'Revenue' => $k['revenue'], 'Gross profit' => number_format((Database::cents($k['revenue']) - Database::cents($k['cost'])) / 100, 2, '.', ''),
                       'Customers' => $k['customers'], 'Average order' => (string)$k['avg']],
            'charts' => [
                'revenue' => ['type' => 'bar', 'title' => 'Revenue and gross profit by month', 'labels' => array_column($f['monthly'], '_id'),
                    'series' => [['label' => 'Revenue', 'data' => array_map(fn($m) => (float)(string)$m['revenue'], $f['monthly'])],
                                 ['label' => 'Gross profit', 'data' => array_map(fn($m) => (float)(string)$m['grossProfit'], $f['monthly'])],
                                 ['label' => '3-month average', 'type' => 'line', 'data' => array_map(fn($m) => (float)(string)$m['movingAvg3'], $f['monthly'])]]],
                'categories' => ['type' => 'doughnut', 'title' => 'Revenue by category', 'labels' => array_column($f['categories'], '_id'),
                    'series' => [['label' => 'Revenue', 'data' => array_map(fn($c) => (float)(string)$c['revenue'], $f['categories'])]]],
            ],
            'tables' => [
                'monthly' => self::table(['_id' => 'Month', 'orders' => 'Orders', 'revenue' => 'Revenue', 'cost' => 'Cost', 'grossProfit' => 'Gross profit', 'margin' => 'Margin %', 'cumulative' => 'Cumulative revenue'], $f['monthly']),
                'products' => self::table(['sku' => 'SKU', 'name' => 'Product', 'qty' => 'Qty', 'revenue' => 'Revenue', 'profit' => 'Gross profit'], $f['products']),
                'customers' => self::table(['code' => 'Code', 'name' => 'Customer', 'orders' => 'Orders', 'revenue' => 'Revenue', 'last' => 'Last order'], $f['customers']),
                'warehouses' => self::table(['warehouse' => 'Warehouse', 'orders' => 'Orders', 'revenue' => 'Revenue'], $f['warehouses']),
                'orderSize' => self::table(['_id' => 'Order value from', 'orders' => 'Orders', 'revenue' => 'Revenue'], array_map(fn($b) => ['_id' => is_numeric((string)$b['_id']) ? number_format((float)(string)$b['_id'], 0) : $b['_id']] + $b, $f['orderSize'])),
            ],
        ];
    }

    // ============================================================= receivables
    private function receivables(string $from, string $to): array
    {
        $tid = $this->tid();
        $ageing = $this->db()->aggregate('vw_invoice_balances', [
            ['$match' => ['tenantId' => $tid, 'balance' => ['$gt' => Database::money(0)]]],
            ['$facet' => [
                'buckets' => [['$group' => ['_id' => '$ageingBucket', 'invoices' => ['$sum' => 1], 'amount' => ['$sum' => '$balance']]]],
                'debtors' => [['$group' => ['_id' => '$customerId', 'customer' => ['$first' => '$customer'], 'invoices' => ['$sum' => 1], 'balance' => ['$sum' => '$balance'],
                                            'overdue' => ['$sum' => ['$cond' => [['$gt' => ['$daysOverdue', 0]], '$balance', 0]]], 'oldest' => ['$max' => '$daysOverdue']]],
                              ['$sort' => ['balance' => -1]], ['$limit' => 25]],
                'overdue' => [['$match' => ['daysOverdue' => ['$gt' => 0]]], ['$sort' => ['daysOverdue' => -1]], ['$limit' => 50],
                              ['$project' => ['invoiceNumber' => 1, 'customer' => 1, 'dueDate' => 1, 'total' => 1, 'balance' => 1, 'daysOverdue' => 1]]],
            ]],
        ])[0];
        $order = ['current', '1-30', '31-60', '61-90', '90+'];
        $by = array_column(Database::plain($ageing['buckets']), null, 'id');
        $buckets = array_map(fn($b) => ['bucket' => $b, 'invoices' => $by[$b]['invoices'] ?? 0, 'amount' => $by[$b]['amount'] ?? '0'], $order);
        $collected = $this->db()->aggregate('salesOrders', [
            ['$match' => ['tenantId' => $tid, 'invoice.payments.date' => $this->range($from, $to)]],
            ['$unwind' => '$invoice.payments'], ['$match' => ['invoice.payments.date' => $this->range($from, $to)]],
            ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$invoice.payments.date', 'timezone' => $this->tz()]], 'amount' => ['$sum' => '$invoice.payments.amount'],
                          'payments' => ['$sum' => 1]]],
            ['$sort' => ['_id' => 1]],
        ]);
        $total = array_sum(array_map(fn($b) => Database::cents($b['amount']), $buckets));
        $overdue = array_sum(array_map(fn($b) => $b['bucket'] !== 'current' ? Database::cents($b['amount']) : 0, $buckets));
        return [
            'kpis' => ['Open receivables' => number_format($total / 100, 2, '.', ''), 'Overdue' => number_format($overdue / 100, 2, '.', ''),
                       'Overdue share %' => $total ? round($overdue * 100 / $total, 1) : 0, 'Debtors' => count($ageing['debtors'])],
            'charts' => [
                'ageing' => ['type' => 'bar', 'title' => 'Receivables ageing (days overdue)', 'labels' => $order,
                             'series' => [['label' => 'Amount', 'data' => array_map(fn($b) => (float)$b['amount'], $buckets)]]],
                'collections' => ['type' => 'line', 'title' => 'Collections by month', 'labels' => array_column($collected, '_id'),
                                  'series' => [['label' => 'Collected', 'data' => array_map(fn($c) => (float)(string)$c['amount'], $collected)]]],
            ],
            'tables' => [
                'ageing' => self::table(['bucket' => 'Bucket', 'invoices' => 'Invoices', 'amount' => 'Amount'], $buckets),
                'debtors' => self::table(['customer' => 'Customer', 'invoices' => 'Open invoices', 'balance' => 'Balance', 'overdue' => 'Overdue', 'oldest' => 'Oldest (days)'], $ageing['debtors']),
                'overdue' => self::table(['invoiceNumber' => 'Invoice', 'customer' => 'Customer', 'dueDate' => 'Due', 'total' => 'Total', 'balance' => 'Balance', 'daysOverdue' => 'Days overdue'], $ageing['overdue']),
            ],
        ];
    }

    // =============================================================== inventory
    private function inventory(string $from, string $to): array
    {
        $tid = $this->tid();
        $since = Database::date(date('Y-m-d', strtotime('-90 days')));
        $f = $this->db()->aggregate('products', [['$match' => ['tenantId' => $tid]], ['$facet' => [
            'valuation' => [['$unwind' => '$stock'],
                ['$group' => ['_id' => '$stock.warehouseId', 'units' => ['$sum' => '$stock.qty'], 'value' => ['$sum' => ['$multiply' => ['$stock.qty', '$avgCost']]]]],
                ['$lookup' => ['from' => 'warehouses', 'localField' => '_id', 'foreignField' => '_id', 'as' => 'w']],
                ['$project' => ['warehouse' => ['$first' => '$w.name'], 'units' => 1, 'value' => ['$round' => ['$value', 2]]]], ['$sort' => ['value' => -1]]],
            'low' => [['$unwind' => '$stock'], ['$match' => ['$expr' => ['$lte' => ['$stock.qty', '$reorderLevel']], 'isActive' => true]],
                ['$lookup' => ['from' => 'warehouses', 'localField' => 'stock.warehouseId', 'foreignField' => '_id', 'as' => 'w']],
                ['$project' => ['sku' => 1, 'name' => 1, 'warehouse' => ['$first' => '$w.name'], 'qty' => '$stock.qty', 'reorderLevel' => 1,
                                'shortfall' => ['$subtract' => ['$reorderLevel', '$stock.qty']]]], ['$sort' => ['shortfall' => -1]], ['$limit' => 100]],
            'slow' => [
                ['$match' => ['totalQty' => ['$gt' => 0]]],
                ['$lookup' => ['from' => 'stockMovements', 'let' => ['p' => '$_id'], 'as' => 'm', 'pipeline' => [
                    ['$match' => ['$expr' => ['$and' => [['$eq' => ['$tenantId', $tid]], ['$eq' => ['$productId', '$$p']], ['$eq' => ['$type', 'sale']], ['$gte' => ['$createdAt', $since]]]]]],
                    ['$limit' => 1]]]],
                ['$match' => ['m' => ['$size' => 0]]],
                ['$project' => ['sku' => 1, 'name' => 1, 'totalQty' => 1, 'value' => ['$round' => [['$multiply' => ['$totalQty', '$avgCost']], 2]]]], ['$sort' => ['value' => -1]], ['$limit' => 50]],
        ]]])[0];
        $moves = $this->db()->aggregate('stockMovements', [
            ['$match' => ['tenantId' => $tid, 'createdAt' => $this->range($from, $to)]],
            ['$group' => ['_id' => ['m' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$createdAt', 'timezone' => $this->tz()]],
                                    'in' => ['$gt' => ['$qtyChange', 0]]], 'qty' => ['$sum' => ['$abs' => '$qtyChange']]]],
            ['$group' => ['_id' => '$_id.m', 'in' => ['$sum' => ['$cond' => ['$_id.in', '$qty', 0]]], 'out' => ['$sum' => ['$cond' => ['$_id.in', 0, '$qty']]]]],
            ['$sort' => ['_id' => 1]],
        ]);
        $value = array_sum(array_map(fn($v) => (float)(string)$v['value'], $f['valuation']));
        return [
            'kpis' => ['Stock value' => number_format($value, 2, '.', ''), 'Units' => array_sum(array_map(fn($v) => (float)(string)$v['units'], $f['valuation'])),
                       'Low-stock lines' => count($f['low']), 'Slow movers (90 days)' => count($f['slow'])],
            'charts' => [
                'valuation' => ['type' => 'doughnut', 'title' => 'Stock value by warehouse', 'labels' => array_column($f['valuation'], 'warehouse'),
                                'series' => [['label' => 'Value', 'data' => array_map(fn($v) => (float)(string)$v['value'], $f['valuation'])]]],
                'flow' => ['type' => 'bar', 'title' => 'Units in / out by month', 'labels' => array_column($moves, '_id'),
                           'series' => [['label' => 'In', 'data' => array_map(fn($m) => (float)(string)$m['in'], $moves)], ['label' => 'Out', 'data' => array_map(fn($m) => (float)(string)$m['out'], $moves)]]],
            ],
            'tables' => [
                'valuation' => self::table(['warehouse' => 'Warehouse', 'units' => 'Units', 'value' => 'Value'], $f['valuation']),
                'low' => self::table(['sku' => 'SKU', 'name' => 'Product', 'warehouse' => 'Warehouse', 'qty' => 'On hand', 'reorderLevel' => 'Reorder level', 'shortfall' => 'Shortfall'], $f['low']),
                'slow' => self::table(['sku' => 'SKU', 'name' => 'Product', 'totalQty' => 'On hand', 'value' => 'Value'], $f['slow']),
            ],
        ];
    }

    // ============================================================== purchasing
    private function purchasing(string $from, string $to): array
    {
        $tid = $this->tid();
        $f = $this->db()->aggregate('purchaseOrders', [
            ['$match' => ['tenantId' => $tid, 'status' => ['$ne' => 'cancelled'], 'orderDate' => $this->range($from, $to)]],
            ['$facet' => [
                'suppliers' => [['$group' => ['_id' => '$supplier._id', 'supplier' => ['$first' => '$supplier.name'], 'orders' => ['$sum' => 1], 'spend' => ['$sum' => '$totals.subtotal']]],
                                ['$sort' => ['spend' => -1]], ['$limit' => 20]],
                'monthly' => [['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$orderDate', 'timezone' => $this->tz()]], 'orders' => ['$sum' => 1], 'spend' => ['$sum' => '$totals.subtotal']]],
                              ['$sort' => ['_id' => 1]]],
                'status' => [['$group' => ['_id' => '$status', 'n' => ['$sum' => 1]]]],
                'leadTime' => [['$match' => ['receipts.0' => ['$exists' => true]]],
                               ['$project' => ['supplier' => '$supplier.name', 'days' => ['$dateDiff' => ['startDate' => '$orderDate', 'endDate' => ['$first' => '$receipts.date'], 'unit' => 'day']]]],
                               ['$group' => ['_id' => '$supplier', 'avgDays' => ['$avg' => '$days'], 'orders' => ['$sum' => 1]]],
                               ['$set' => ['avgDays' => ['$round' => ['$avgDays', 1]]]], ['$sort' => ['avgDays' => -1]], ['$limit' => 20]],
            ]],
        ])[0];
        $payables = $this->db()->aggregate('supplierInvoices', [
            ['$match' => ['tenantId' => $tid, 'status' => 'open', 'balance' => ['$gt' => Database::money(0)]]],
            ['$sort' => ['dueDate' => 1]], ['$limit' => 50],
            ['$project' => ['invoiceNumber' => 1, 'supplier' => '$supplier.name', 'dueDate' => 1, 'total' => 1, 'balance' => 1,
                            'daysToDue' => ['$dateDiff' => ['startDate' => '$$NOW', 'endDate' => '$dueDate', 'unit' => 'day']]]],
        ]);
        $spend = array_sum(array_map(fn($m) => Database::cents($m['spend']), $f['monthly']));
        $open = array_sum(array_map(fn($p) => Database::cents($p['balance']), $payables));
        return [
            'kpis' => ['Purchase orders' => array_sum(array_column($f['monthly'], 'orders')), 'Spend' => number_format($spend / 100, 2, '.', ''),
                       'Open payables (next 50)' => number_format($open / 100, 2, '.', ''), 'Suppliers used' => count($f['suppliers'])],
            'charts' => [
                'spend' => ['type' => 'bar', 'title' => 'Purchase spend by month', 'labels' => array_column($f['monthly'], '_id'),
                            'series' => [['label' => 'Spend', 'data' => array_map(fn($m) => (float)(string)$m['spend'], $f['monthly'])]]],
                'suppliers' => ['type' => 'doughnut', 'title' => 'Top suppliers by spend', 'labels' => array_slice(array_column($f['suppliers'], 'supplier'), 0, 8),
                                'series' => [['label' => 'Spend', 'data' => array_map(fn($s) => (float)(string)$s['spend'], array_slice($f['suppliers'], 0, 8))]]],
            ],
            'tables' => [
                'suppliers' => self::table(['supplier' => 'Supplier', 'orders' => 'Orders', 'spend' => 'Spend'], $f['suppliers']),
                'leadTime' => self::table(['_id' => 'Supplier', 'orders' => 'Orders received', 'avgDays' => 'Avg. lead time (days)'], $f['leadTime']),
                'payables' => self::table(['invoiceNumber' => 'Invoice', 'supplier' => 'Supplier', 'dueDate' => 'Due', 'total' => 'Total', 'balance' => 'Balance', 'daysToDue' => 'Days to due'], $payables),
            ],
        ];
    }

    // ====================================================================== hr
    private function hr(string $from, string $to): array
    {
        $tid = $this->tid();
        $f = $this->db()->aggregate('employees', [['$match' => ['tenantId' => $tid]], ['$facet' => [
            'departments' => [['$match' => ['status' => ['$ne' => 'terminated']]],
                ['$group' => ['_id' => '$departmentId', 'headcount' => ['$sum' => 1], 'payroll' => ['$sum' => ['$add' => ['$salary.basic', '$salary.allowances']]],
                              'avgTenureDays' => ['$avg' => ['$dateDiff' => ['startDate' => '$hireDate', 'endDate' => '$$NOW', 'unit' => 'day']]]]],
                ['$lookup' => ['from' => 'departments', 'localField' => '_id', 'foreignField' => '_id', 'as' => 'd']],
                ['$project' => ['department' => ['$ifNull' => [['$first' => '$d.name'], 'Unassigned']], 'headcount' => 1, 'payroll' => 1,
                                'avgTenureYears' => ['$round' => [['$divide' => ['$avgTenureDays', 365]], 1]]]], ['$sort' => ['headcount' => -1]]],
            'types' => [['$match' => ['status' => ['$ne' => 'terminated']]], ['$group' => ['_id' => '$employmentType', 'n' => ['$sum' => 1]]]],
            'gender' => [['$match' => ['status' => ['$ne' => 'terminated']]], ['$group' => ['_id' => '$gender', 'n' => ['$sum' => 1]]]],
            'hires' => [['$match' => ['hireDate' => $this->range($from, $to)]], ['$count' => 'n']],
            'exits' => [['$match' => ['terminationDate' => $this->range($from, $to)]], ['$count' => 'n']],
        ]]])[0];
        $payroll = $this->db()->aggregate('payrollRuns', [
            ['$match' => ['tenantId' => $tid, 'status' => ['$in' => ['approved', 'paid']]]], ['$sort' => ['period.year' => 1, 'period.month' => 1]],
            ['$project' => ['_id' => ['$concat' => [['$toString' => '$period.year'], '-', ['$cond' => [['$lt' => ['$period.month', 10]], '0', '']], ['$toString' => '$period.month']]],
                            'gross' => '$totals.gross', 'net' => '$totals.net', 'employees' => ['$size' => '$payslips']]],
        ]);
        $c = fn($s) => ['$sum' => ['$cond' => [['$eq' => ['$status', $s]], 1, 0]]];
        $att = $this->db()->aggregate('attendance', [
            ['$match' => ['tenantId' => $tid, 'date' => ['$gte' => Database::day(max($from, date('Y-m-d', strtotime('-90 days')))), '$lte' => Database::day($to)]]],
            ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$date']], 'present' => $c('present'), 'late' => $c('late'),
                          'absent' => $c('absent'), 'onLeave' => $c('on_leave'), 'halfDay' => $c('half_day'), 'total' => ['$sum' => 1]]],
            ['$set' => ['rate' => ['$round' => [['$multiply' => [['$divide' => [['$add' => ['$present', '$late', ['$multiply' => ['$halfDay', 0.5]]]], '$total']], 100]], 1]]]],
            ['$sort' => ['_id' => 1]],
        ]);
        $leave = $this->db()->aggregate('leaveRequests', [
            ['$match' => ['tenantId' => $tid, 'status' => 'approved', 'startDate' => ['$gte' => Database::day($from), '$lte' => Database::day($to)]]],
            ['$group' => ['_id' => '$leaveTypeName', 'requests' => ['$sum' => 1], 'days' => ['$sum' => '$days']]], ['$sort' => ['days' => -1]],
        ]);
        $head = array_sum(array_column($f['departments'], 'headcount'));
        return [
            'kpis' => ['Headcount' => $head, 'Hires in period' => $f['hires'][0]['n'] ?? 0, 'Exits in period' => $f['exits'][0]['n'] ?? 0,
                       'Monthly gross payroll' => number_format(array_sum(array_map(fn($d) => Database::cents($d['payroll']), $f['departments'])) / 100, 2, '.', '')],
            'charts' => [
                'departments' => ['type' => 'bar', 'title' => 'Headcount by department', 'labels' => array_column($f['departments'], 'department'),
                                  'series' => [['label' => 'Employees', 'data' => array_column($f['departments'], 'headcount')]]],
                'payroll' => ['type' => 'line', 'title' => 'Payroll cost by month', 'labels' => array_column($payroll, '_id'),
                              'series' => [['label' => 'Gross', 'data' => array_map(fn($p) => (float)(string)$p['gross'], $payroll)], ['label' => 'Net', 'data' => array_map(fn($p) => (float)(string)$p['net'], $payroll)]]],
            ],
            'tables' => [
                'departments' => self::table(['department' => 'Department', 'headcount' => 'Headcount', 'payroll' => 'Monthly gross', 'avgTenureYears' => 'Avg. tenure (years)'], $f['departments']),
                'attendance' => self::table(['_id' => 'Month', 'present' => 'Present', 'late' => 'Late', 'halfDay' => 'Half day', 'absent' => 'Absent', 'onLeave' => 'On leave', 'rate' => 'Attendance %'], $att),
                'leave' => self::table(['_id' => 'Leave type', 'requests' => 'Requests', 'days' => 'Days'], $leave),
                'payroll' => self::table(['_id' => 'Month', 'employees' => 'Employees', 'gross' => 'Gross', 'net' => 'Net'], $payroll),
            ],
        ];
    }

    // ================================================================= finance
    private function finance(string $from, string $to): array
    {
        $tid = $this->tid();
        $rows = $this->db()->aggregate('journalEntries', [
            ['$match' => ['tenantId' => $tid, 'status' => 'posted', 'date' => $this->range($from, $to)]],
            ['$unwind' => '$lines'],
            ['$lookup' => ['from' => 'accounts', 'localField' => 'lines.accountId', 'foreignField' => '_id', 'as' => 'a', 'pipeline' => [['$project' => ['type' => 1]]]]],
            ['$set' => ['type' => ['$first' => '$a.type']]], ['$match' => ['type' => ['$in' => ['revenue', 'expense']]]],
            ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$date', 'timezone' => $this->tz()]],
                          'revenue' => ['$sum' => ['$cond' => [['$eq' => ['$type', 'revenue']], ['$subtract' => ['$lines.credit', '$lines.debit']], 0]]],
                          'expenses' => ['$sum' => ['$cond' => [['$eq' => ['$type', 'expense']], ['$subtract' => ['$lines.debit', '$lines.credit']], 0]]]]],
            ['$set' => ['profit' => ['$subtract' => ['$revenue', '$expenses']]]], ['$sort' => ['_id' => 1]],
        ]);
        $exp = $this->db()->aggregate('journalEntries', [
            ['$match' => ['tenantId' => $tid, 'status' => 'posted', 'date' => $this->range($from, $to)]], ['$unwind' => '$lines'],
            ['$lookup' => ['from' => 'accounts', 'localField' => 'lines.accountId', 'foreignField' => '_id', 'as' => 'a', 'pipeline' => [['$project' => ['type' => 1]]]]],
            ['$match' => ['a.type' => 'expense']],
            ['$group' => ['_id' => '$lines.accountName', 'amount' => ['$sum' => ['$subtract' => ['$lines.debit', '$lines.credit']]]]], ['$sort' => ['amount' => -1]],
        ]);
        $cash = [];
        foreach (['CASH', 'BANK', 'AR', 'AP'] as $k) {
            $acc = Ledger::system($k);
            $b = $this->db()->aggregate('journalEntries', [['$match' => ['tenantId' => $tid, 'status' => 'posted', 'lines.accountId' => $acc['_id']]], ['$unwind' => '$lines'],
                ['$match' => ['lines.accountId' => $acc['_id']]], ['$group' => ['_id' => null, 'b' => ['$sum' => ['$subtract' => ['$lines.debit', '$lines.credit']]]]]]);
            $v = Database::cents($b[0]['b'] ?? 0);
            $cash[$acc['name']] = number_format(($k === 'AP' ? -$v : $v) / 100, 2, '.', '');
        }
        $rev = array_sum(array_map(fn($r) => Database::cents($r['revenue']), $rows));
        $ex = array_sum(array_map(fn($r) => Database::cents($r['expenses']), $rows));
        return [
            'kpis' => ['Revenue' => number_format($rev / 100, 2, '.', ''), 'Expenses' => number_format($ex / 100, 2, '.', ''), 'Net profit' => number_format(($rev - $ex) / 100, 2, '.', '')] + $cash,
            'charts' => [
                'pl' => ['type' => 'bar', 'title' => 'Revenue, expenses and profit by month', 'labels' => array_column($rows, '_id'),
                         'series' => [['label' => 'Revenue', 'data' => array_map(fn($r) => (float)(string)$r['revenue'], $rows)],
                                      ['label' => 'Expenses', 'data' => array_map(fn($r) => (float)(string)$r['expenses'], $rows)],
                                      ['label' => 'Profit', 'type' => 'line', 'data' => array_map(fn($r) => (float)(string)$r['profit'], $rows)]]],
                'expenses' => ['type' => 'doughnut', 'title' => 'Expenses by account', 'labels' => array_column($exp, '_id'),
                               'series' => [['label' => 'Amount', 'data' => array_map(fn($e) => (float)(string)$e['amount'], $exp)]]],
            ],
            'tables' => [
                'monthly' => self::table(['_id' => 'Month', 'revenue' => 'Revenue', 'expenses' => 'Expenses', 'profit' => 'Profit'], $rows),
                'expenses' => self::table(['_id' => 'Account', 'amount' => 'Amount'], $exp),
            ],
        ];
    }

    // =============================================================== dashboard
    /** KPI tiles for the home page, only for the modules the user may see. */
    public function dashboard(Request $req): Response
    {
        $tid = $this->tid();
        $db = $this->db();
        $out = [];
        $monthStart = Database::date(date('Y-m-01 00:00:00'));
        $lastStart = Database::date(date('Y-m-01 00:00:00', strtotime('first day of last month')));
        if (TenantContext::can('sales.view')) {
            $s = $db->aggregate('salesOrders', [
                ['$match' => ['tenantId' => $tid, 'status' => ['$in' => ['confirmed', 'delivered']], 'orderDate' => ['$gte' => $lastStart]]],
                ['$group' => ['_id' => ['$gte' => ['$orderDate', $monthStart]], 'revenue' => ['$sum' => '$totals.subtotal'], 'orders' => ['$sum' => 1]]],
            ]);
            $by = [];
            foreach ($s as $r) {
                $by[$r['_id'] ? 'this' : 'last'] = $r;
            }
            $out['sales'] = ['revenue' => (string)($by['this']['revenue'] ?? '0'), 'orders' => $by['this']['orders'] ?? 0, 'lastRevenue' => (string)($by['last']['revenue'] ?? '0'),
                             'drafts' => $db->count('salesOrders', ['tenantId' => $tid, 'status' => 'draft'])];
            $ar = $db->aggregate('salesOrders', [['$match' => ['tenantId' => $tid, 'invoice.status' => 'issued', 'invoice.balance' => ['$gt' => Database::money(0)]]],
                ['$group' => ['_id' => null, 'open' => ['$sum' => '$invoice.balance'], 'overdue' => ['$sum' => ['$cond' => [['$lt' => ['$invoice.dueDate', '$$NOW']], '$invoice.balance', 0]]]]]]);
            $out['receivables'] = ['open' => (string)($ar[0]['open'] ?? '0'), 'overdue' => (string)($ar[0]['overdue'] ?? '0')];
            $out['trend'] = Database::plain($db->aggregate('salesOrders', [
                ['$match' => ['tenantId' => $tid, 'status' => ['$in' => ['confirmed', 'delivered']], 'orderDate' => ['$gte' => Database::date(date('Y-m-d', strtotime('-29 days')))]]],
                ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m-%d', 'date' => '$orderDate', 'timezone' => $this->tz()]], 'revenue' => ['$sum' => '$totals.subtotal']]],
                ['$sort' => ['_id' => 1]],
            ]));
        }
        if (TenantContext::can('inventory.view')) {
            $low = $db->aggregate('products', [['$match' => ['tenantId' => $tid, 'isActive' => true]],
                ['$match' => ['$expr' => ['$lte' => ['$totalQty', '$reorderLevel']]]], ['$count' => 'n']]);
            $val = $db->aggregate('products', [['$match' => ['tenantId' => $tid]], ['$group' => ['_id' => null, 'v' => ['$sum' => ['$multiply' => ['$totalQty', '$avgCost']]]]]]);
            $out['inventory'] = ['low' => $low[0]['n'] ?? 0, 'value' => (string)round((float)(string)($val[0]['v'] ?? 0), 2), 'products' => $db->count('products', ['tenantId' => $tid, 'isActive' => true])];
        }
        if (TenantContext::can('hr.employees.view')) {
            $out['hr'] = ['employees' => $db->count('employees', ['tenantId' => $tid, 'status' => ['$ne' => 'terminated']]),
                          'pendingLeave' => $db->count('leaveRequests', ['tenantId' => $tid, 'status' => 'pending']),
                          'presentToday' => $db->count('attendance', ['tenantId' => $tid, 'date' => Database::day(date('Y-m-d')), 'status' => ['$in' => ['present', 'late', 'half_day']]])];
        }
        if (TenantContext::can('procurement.view')) {
            $ap = $db->aggregate('supplierInvoices', [['$match' => ['tenantId' => $tid, 'status' => 'open', 'balance' => ['$gt' => Database::money(0)]]],
                ['$group' => ['_id' => null, 'open' => ['$sum' => '$balance'], 'dueSoon' => ['$sum' => ['$cond' => [['$lte' => ['$dueDate', Database::date(date('Y-m-d', strtotime('+7 days')))]], '$balance', 0]]]]]]);
            $out['procurement'] = ['payables' => (string)($ap[0]['open'] ?? '0'), 'dueSoon' => (string)($ap[0]['dueSoon'] ?? '0'),
                                   'toReceive' => $db->count('purchaseOrders', ['tenantId' => $tid, 'status' => ['$in' => ['approved', 'partially_received']]]),
                                   'toApprove' => $db->count('purchaseRequests', ['tenantId' => $tid, 'status' => 'submitted'])];
        }
        if (TenantContext::can('finance.view')) {
            $cash = 0;
            foreach (['CASH', 'BANK'] as $k) {
                $id = Ledger::system($k)['_id'];
                $b = $db->aggregate('journalEntries', [['$match' => ['tenantId' => $tid, 'status' => 'posted', 'lines.accountId' => $id]], ['$unwind' => '$lines'],
                    ['$match' => ['lines.accountId' => $id]], ['$group' => ['_id' => null, 'b' => ['$sum' => ['$subtract' => ['$lines.debit', '$lines.credit']]]]]]);
                $cash += Database::cents($b[0]['b'] ?? 0);
            }
            $out['finance'] = ['cash' => number_format($cash / 100, 2, '.', '')];
        }
        return Response::json($out + ['currency' => TenantContext::setting('currency')]);
    }
}
