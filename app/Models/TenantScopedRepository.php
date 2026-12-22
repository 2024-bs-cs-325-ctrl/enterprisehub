<?php
declare(strict_types=1);

namespace App\Models;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use MongoDB\BSON\ObjectId;

/**
 * Base class for ALL tenant-owned data access (application-level isolation).
 *
 * Every read, update and delete filter is merged with
 *   { tenantId: <tenant from the authenticated session> }
 * and every insert gets that tenantId, ignoring any tenantId in the input.
 * A document of another company therefore behaves exactly like one that does
 * not exist (404) — its existence is not even revealed.
 *
 * Subclasses declare:
 *   $collection   collection name
 *   $fillable     fields a create/update may write (mass-assignment whitelist)
 *   $searchable   fields matched by ?search= (case-insensitive contains)
 *   $sortable     sort key  => field  (whitelist for ?sort=)
 *   $filterable   filter key => field (whitelist for ?filter[key]=)
 *   $dateField    field used by ?from= / ?to=
 *   $projection   fields returned by lists (null = all)
 * Filter values arrive as strings; filterCast() converts them (ObjectId, bool, int).
 */
abstract class TenantScopedRepository
{
    protected string $collection;
    protected string $label = 'Record';
    protected array $fillable = [];
    protected array $searchable = [];
    protected array $sortable = ['created' => 'createdAt'];
    protected array $filterable = [];
    protected ?string $dateField = null;
    protected ?array $projection = null;
    protected string $defaultSort = 'created';
    protected string $defaultDir = 'desc';

    protected function db(): Database
    {
        return Database::instance();
    }

    protected function tenantId(): ObjectId
    {
        return TenantContext::requireTenantId();
    }

    /** Merge a filter with the tenant condition (the tenant always wins). */
    protected function scoped(array $filter = []): array
    {
        return ['tenantId' => $this->tenantId()] + array_diff_key($filter, ['tenantId' => 1]);
    }

    public function find(string|ObjectId $id): ?array
    {
        $oid = Database::id($id);
        return $oid ? $this->db()->findOne($this->collection, $this->scoped(['_id' => $oid])) : null;
    }

    public function findOrFail(string|ObjectId $id): array
    {
        return $this->find($id) ?? throw HttpException::notFound($this->label);
    }

    public function exists(string|ObjectId $id): bool
    {
        $oid = Database::id($id);
        return $oid !== null && $this->db()->exists($this->collection, $this->scoped(['_id' => $oid]));
    }

    public function count(array $filter = []): int
    {
        return $this->db()->count($this->collection, $this->scoped($filter));
    }

    /** All documents matching a filter (for dropdowns). */
    public function all(array $filter = [], array $sort = ['_id' => 1], ?array $projection = null): array
    {
        $opts = ['sort' => $sort];
        if ($projection ?? $this->projection) {
            $opts['projection'] = $projection ?? $this->projection;
        }
        return $this->db()->find($this->collection, $this->scoped($filter), $opts);
    }

    /**
     * Server-side search / filter / sort / pagination for data tables.
     * Query params: page, per_page, search, sort, dir, filter[key]=value, from, to
     * @return array{data: list<array>, meta: array}
     */
    public function paginate(array $q, array $extraFilter = []): array
    {
        $and = [$this->scoped($extraFilter)];

        $search = trim((string)($q['search'] ?? ''));
        if ($search !== '' && $this->searchable) {
            $rx = Database::contains(mb_substr($search, 0, 100));
            $and[] = ['$or' => array_map(fn($f) => [$f => $rx], $this->searchable)];
        }
        foreach ((array)($q['filter'] ?? []) as $key => $value) {
            if (isset($this->filterable[$key]) && is_scalar($value) && $value !== '') {
                $and[] = [$this->filterable[$key] => $this->filterCast($key, (string)$value)];
            }
        }
        if ($this->dateField) {
            $range = [];
            foreach (['from' => '$gte', 'to' => '$lte'] as $bound => $op) {
                if (!empty($q[$bound]) && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)$q[$bound])) {
                    $range[$op] = Database::date($q[$bound] . ($bound === 'to' ? ' 23:59:59' : ' 00:00:00'));
                }
            }
            if ($range) {
                $and[] = [$this->dateField => $range];
            }
        }
        $filter = count($and) === 1 ? $and[0] : ['$and' => $and];

        $sortKey = (string)($q['sort'] ?? $this->defaultSort);
        $sortField = $this->sortable[$sortKey] ?? $this->sortable[$this->defaultSort];
        $dir = strtolower((string)($q['dir'] ?? $this->defaultDir)) === 'asc' ? 1 : -1;

        $perPage = max(1, min((int)($q['per_page'] ?? config('pagination.per_page')), (int)config('pagination.max_per_page')));
        $page = max(1, (int)($q['page'] ?? 1));

        $total = $this->db()->count($this->collection, $filter);
        $lastPage = max(1, (int)ceil($total / $perPage));
        $page = min($page, $lastPage);

        $opts = ['sort' => [$sortField => $dir, '_id' => $dir], 'skip' => ($page - 1) * $perPage, 'limit' => $perPage];
        if ($this->projection) {
            $opts['projection'] = $this->projection;
        }
        return ['data' => $this->db()->find($this->collection, $filter, $opts), 'meta' => [
            'page' => $page, 'per_page' => $perPage, 'total' => $total, 'last_page' => $lastPage,
            'sort' => $sortKey, 'dir' => $dir === 1 ? 'asc' : 'desc',
        ]];
    }

    /** Convert a ?filter[key]= string to the stored type. Override for custom keys. */
    protected function filterCast(string $key, string $value): mixed
    {
        $field = $this->filterable[$key];
        if (str_ends_with($field, 'Id') || str_ends_with($field, '._id')) {
            return Database::id($value) ?? new ObjectId('000000000000000000000000');   // invalid id → matches nothing
        }
        return match ($value) { 'true' => true, 'false' => false, default => $value };
    }

    public function create(array $data): ObjectId
    {
        $doc = array_intersect_key($data, array_flip($this->fillable));
        $doc['tenantId'] = $this->tenantId();                // never from input
        $doc['createdAt'] ??= Database::now();
        return $this->db()->insertOne($this->collection, $doc);
    }

    public function update(string|ObjectId $id, array $data): void
    {
        $set = array_intersect_key($data, array_flip($this->fillable));
        unset($set['tenantId'], $set['_id']);
        $oid = Database::id($id) ?? throw HttpException::notFound($this->label);
        $r = $this->db()->updateOne($this->collection, $this->scoped(['_id' => $oid]),
            ['$set' => $set + ['updatedAt' => Database::now()]]);
        if ($r['matched'] === 0) {
            throw HttpException::notFound($this->label);
        }
    }

    public function delete(string|ObjectId $id): void
    {
        $oid = Database::id($id) ?? throw HttpException::notFound($this->label);
        if ($this->db()->deleteOne($this->collection, $this->scoped(['_id' => $oid])) === 0) {
            throw HttpException::notFound($this->label);
        }
    }
}
