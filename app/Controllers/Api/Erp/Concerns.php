<?php
declare(strict_types=1);

namespace App\Controllers\Api\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\ListQuery;
use App\Core\Request;
use App\Core\Response;
use App\Core\TenantContext;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\ObjectId;

/** Helpers shared by the company-workspace API controllers. Everything is scoped to the session's tenant. */
trait Concerns
{
    protected array $searchFields = [];

    protected function tid(): ObjectId
    {
        return TenantContext::requireTenantId();
    }

    protected function db(): Database
    {
        return Database::instance();
    }

    /** A document of THIS company by id, or 404 (another company's id behaves like a missing one). */
    protected function doc(string $coll, mixed $id, string $label, array $options = []): array
    {
        $oid = Database::id($id) ?? throw HttpException::notFound($label);
        return $this->db()->findOne($coll, ['_id' => $oid, 'tenantId' => $this->tid()], $options) ?? throw HttpException::notFound($label);
    }

    /** Paginated, sorted, searchable list of this company's documents ($facet: rows + total in one round trip). */
    protected function paged(Request $req, string $coll, array $sortable, string $default, string $dir, array $match, array $extra = []): Response
    {
        $q = new ListQuery($req->query(), $sortable, $default, $dir);
        if ($q->search !== '' && $this->searchFields) {
            $rx = Database::contains($q->search);
            $or = ['$or' => array_map(fn($f) => [$f => $rx], $this->searchFields)];
            $match = $match ? ['$and' => [$match, $or]] : $or;
        }
        $r = $q->scoped($coll, $match, $extra);
        return Response::json($r['data'], null, 200, $r['meta']);
    }

    protected function search(string ...$fields): static
    {
        $this->searchFields = $fields;
        return $this;
    }

    protected function listQuery(Request $req): ListQuery
    {
        return new ListQuery($req->query(), ['x' => '_id'], 'x');
    }

    protected function filter(Request $req, string $key): ?string
    {
        $f = $req->query('filter');
        $v = is_array($f) ? ($f[$key] ?? null) : null;
        return is_scalar($v) && (string)$v !== '' ? (string)$v : null;
    }

    protected static function money(mixed $v): Decimal128
    {
        return Database::money(Database::cents($v));
    }

    protected static function plain(mixed $v): mixed
    {
        return Database::plain($v);
    }

    /** Plan limit of the company (users | employees | warehouses). */
    protected function limit(string $key): int
    {
        return (int)(TenantContext::tenant()['plan']['max_' . $key] ?? 0);
    }

    /** "Y-m-d" (validated) → calendar date (UTC midnight). */
    protected static function day(?string $ymd): ?\MongoDB\BSON\UTCDateTime
    {
        return $ymd ? Database::day($ymd) : null;
    }
}
