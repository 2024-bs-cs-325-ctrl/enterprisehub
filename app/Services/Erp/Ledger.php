<?php
declare(strict_types=1);

namespace App\Services\Erp;

use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Core\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\UTCDateTime;

/**
 * Double-entry posting. Every automatic posting (sales, receipts, payroll,
 * stock adjustments…) goes through post(), so all journal entries share one
 * shape. The collection validator independently rejects an unbalanced entry
 * or a two-sided line ($expr rule C-5), so a bug here cannot corrupt the books.
 */
final class Ledger
{
    /** @var array<string, array<string, array>> tenant => systemKey => account */
    private static array $cache = [];

    /** Account with a systemKey (CASH, AR, SALES …) of the session's company. */
    public static function system(string $key): array
    {
        $tid = TenantContext::requireTenantId();
        $t = (string)$tid;
        if (!isset(self::$cache[$t])) {
            self::$cache[$t] = [];
            foreach (Database::instance()->find('accounts', ['tenantId' => $tid, 'systemKey' => ['$type' => 'string']]) as $a) {
                self::$cache[$t][$a['systemKey']] = $a;
            }
        }
        return self::$cache[$t][$key] ?? throw new HttpException(500, "Account $key is missing from the chart of accounts.");
    }

    /** A postable (non-group, active) account of this company, by id. */
    public static function account(string|ObjectId $id, string $field = 'account_id'): array
    {
        $oid = Database::id($id);
        $a = $oid ? Database::instance()->findOne('accounts', ['_id' => $oid, 'tenantId' => TenantContext::requireTenantId()]) : null;
        if (!$a) {
            throw ValidationException::field($field, 'The selected account is invalid.');
        }
        if ($a['isGroup'] || !$a['isActive']) {
            throw ValidationException::field($field, "Account {$a['code']} {$a['name']} is " . ($a['isGroup'] ? 'a group account' : 'inactive') . ' and cannot be posted to.');
        }
        return $a;
    }

    /**
     * @param list<array{0: array|string, 1: int, 2: int, 3?: ?string}> $lines [account|systemKey, debit cents, credit cents, memo]
     * @param array{id?: ?ObjectId, number?: ?string, party?: ?string, reference?: ?string} $ref
     */
    public static function post(UTCDateTime $date, string $description, string $sourceType, array $lines, array $ref = []): ObjectId
    {
        $db = Database::instance();
        $tid = TenantContext::requireTenantId();
        $rows = [];
        $dr = $cr = 0;
        foreach ($lines as $l) {
            [$acct, $d, $c] = $l;
            if ($d < 0 || $c < 0) {
                throw new \LogicException('Negative journal amount');
            }
            if ($d === 0 && $c === 0) {
                continue;
            }
            if ($d > 0 && $c > 0) {                       // net a two-sided line
                [$d, $c] = $d >= $c ? [$d - $c, 0] : [0, $c - $d];
            }
            $a = is_string($acct) ? self::system($acct) : $acct;
            $rows[] = ['accountId' => $a['_id'], 'accountCode' => $a['code'], 'accountName' => $a['name'],
                       'debit' => Database::money($d), 'credit' => Database::money($c), 'memo' => $l[3] ?? null];
            $dr += $d;
            $cr += $c;
        }
        if ($dr !== $cr) {
            throw ValidationException::field('lines', sprintf('The entry does not balance: debits %s, credits %s.', number_format($dr / 100, 2), number_format($cr / 100, 2)));
        }
        if (count($rows) < 2 || $dr === 0) {
            throw ValidationException::field('lines', 'An entry needs at least one debit and one credit.');
        }
        $now = Database::now();
        return $db->insertOne('journalEntries', [
            'tenantId' => $tid, 'number' => $db->nextNumber($tid, 'JE'), 'date' => $date, 'description' => mb_substr($description, 0, 255),
            'source' => ['type' => $sourceType, 'id' => $ref['id'] ?? null, 'number' => $ref['number'] ?? null],
            'status' => 'posted', 'lines' => $rows, 'totals' => ['debit' => Database::money($dr), 'credit' => Database::money($cr)],
            'party' => $ref['party'] ?? null, 'reference' => $ref['reference'] ?? null,
            'createdBy' => TenantContext::userId(), 'postedAt' => $now, 'createdAt' => $now,
        ]);
    }

    /** Payment account for a method: cash → CASH, everything else → BANK. */
    public static function forMethod(string $method): array
    {
        return self::system($method === 'cash' ? 'CASH' : 'BANK');
    }
}
