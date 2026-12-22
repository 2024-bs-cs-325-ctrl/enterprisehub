<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Parses list parameters (?page, per_page, sort, dir, search) against a
 * whitelist of sortable fields, and builds the paginated response meta.
 * Used by lists that are not tenant-scoped (platform administration).
 */
final class ListQuery
{
    public readonly int $page;
    public readonly int $perPage;
    public readonly string $sortKey;
    public readonly int $dir;
    public readonly string $search;

    public function __construct(private array $q, private array $sortable, string $defaultSort, string $defaultDir = 'desc')
    {
        // every parameter may arrive as an array (?sort[$where]=…): only scalars are used
        $s = fn(string $k, string $d) => is_scalar($q[$k] ?? null) ? (string)$q[$k] : $d;
        $this->perPage = max(1, min((int)$s('per_page', (string)Config::get('pagination.per_page')), (int)Config::get('pagination.max_per_page')));
        $this->page = max(1, (int)$s('page', '1'));
        $key = $s('sort', $defaultSort);
        $this->sortKey = isset($sortable[$key]) ? $key : $defaultSort;
        $this->dir = strtolower($s('dir', $defaultDir)) === 'asc' ? 1 : -1;
        $this->search = mb_substr(trim($s('search', '')), 0, 100);
    }

    /** Scalar ?filter[key]= value or null. */
    public function filter(string $key): ?string
    {
        $v = $this->q['filter'][$key] ?? null;
        return is_scalar($v) && (string)$v !== '' ? (string)$v : null;
    }

    public function sort(): array
    {
        return [$this->sortable[$this->sortKey] => $this->dir, '_id' => $this->dir];
    }

    /**
     * Run a paginated aggregation: $match, then (count | sort/skip/limit/$extra)
     * in one $facet round-trip. Returns ['data' => [...], 'meta' => [...]].
     */
    public function aggregate(string $coll, array $match, array $extra = []): array
    {
        $r = Database::instance()->aggregate($coll, [
            ['$match' => (object)$match],
            ['$facet' => [
                'total' => [['$count' => 'n']],
                'rows'  => array_merge([['$sort' => $this->sort()], ['$skip' => ($this->page - 1) * $this->perPage], ['$limit' => $this->perPage]], $extra),
            ]],
        ])[0];
        $total = (int)($r['total'][0]['n'] ?? 0);
        return ['data' => Database::plain($r['rows']), 'meta' => $this->meta($total)];
    }

    /**
     * Same as aggregate(), restricted to the session's company: the tenant
     * condition is added here, so a list can never forget it.
     */
    public function scoped(string $coll, array $match, array $extra = []): array
    {
        return $this->aggregate($coll, ['tenantId' => TenantContext::requireTenantId()] + array_diff_key($match, ['tenantId' => 1]), $extra);
    }

    /** ?from=YYYY-MM-DD&to=YYYY-MM-DD → [$gte, $lte] condition (or null). $calendar: dates stored as UTC midnight. */
    public function range(bool $calendar = false): ?array
    {
        $r = [];
        foreach (['from' => '$gte', 'to' => '$lte'] as $k => $op) {
            $v = $this->q[$k] ?? null;
            if (is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v)) {
                $r[$op] = $calendar ? Database::day($v) : Database::date($v . ($k === 'to' ? ' 23:59:59' : ' 00:00:00'));
            }
        }
        return $r ?: null;
    }

    public function meta(int $total): array
    {
        return ['page' => $this->page, 'per_page' => $this->perPage, 'total' => $total,
                'last_page' => max(1, (int)ceil($total / $this->perPage)), 'sort' => $this->sortKey, 'dir' => $this->dir === 1 ? 'asc' : 'desc'];
    }
}
