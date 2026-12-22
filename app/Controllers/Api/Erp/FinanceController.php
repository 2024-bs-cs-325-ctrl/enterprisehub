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
use App\Services\Erp\Sales;
use MongoDB\BSON\ObjectId;

/**
 * Finance (Phase 11): chart of accounts, journal entries, income/expense,
 * general ledger, trial balance, profit & loss, balance sheet.
 * Balances are always computed from the posted journal (no stored balances
 * that could drift).
 */
final class FinanceController
{
    use Concerns;

    /** account id => [debit, credit] in cents, from posted entries (optionally up to / between dates). */
    private function sums(?array $dateRange = null): array
    {
        $match = ['tenantId' => $this->tid(), 'status' => 'posted'];
        if ($dateRange) {
            $match['date'] = $dateRange;
        }
        $out = [];
        foreach ($this->db()->aggregate('journalEntries', [
            ['$match' => $match], ['$unwind' => '$lines'],
            ['$group' => ['_id' => '$lines.accountId', 'd' => ['$sum' => '$lines.debit'], 'c' => ['$sum' => '$lines.credit']]],
        ]) as $r) {
            $out[(string)$r['_id']] = [Database::cents($r['d']), Database::cents($r['c'])];
        }
        return $out;
    }

    private static function natural(string $type, int $d, int $c): int
    {
        return in_array($type, ['asset', 'expense'], true) ? $d - $c : $c - $d;
    }

    // ================================================================ accounts
    public function accounts(Request $req): Response
    {
        $accts = $this->db()->find('accounts', ['tenantId' => $this->tid()], ['sort' => ['code' => 1]]);
        $sums = $this->sums();
        $rows = [];
        foreach ($accts as $a) {
            [$d, $c] = $sums[(string)$a['_id']] ?? [0, 0];
            $rows[(string)$a['_id']] = self::plain($a) + ['debit' => $d, 'credit' => $c, 'balance' => self::natural($a['type'], $d, $c)];
        }
        foreach ($rows as $id => $r) {                         // roll leaf balances up to their group
            if ($r['parentId'] && isset($rows[$r['parentId']])) {
                $rows[$r['parentId']]['balance'] += $r['balance'];
            }
        }
        return Response::json(array_values(array_map(fn($r) => ['balance' => number_format($r['balance'] / 100, 2, '.', '')] + $r, $rows)));
    }

    public function saveAccount(Request $req): Response
    {
        $id = $req->param('id');
        $old = $id ? $this->doc('accounts', $id, 'Account') : null;
        $d = Validator::make($req->body(), ['code' => ['required', 'regex:/^[0-9]{3,10}$/'], 'name' => 'required|string|max:120',
            'type' => 'required|in:asset,liability,equity,revenue,expense', 'parent_id' => 'nullable|exists:accounts', 'is_group' => 'boolean',
            'is_active' => 'boolean', 'description' => 'nullable|string|max:255'], ['parent_id' => 'parent account']);
        $parent = !empty($d['parent_id']) ? $this->doc('accounts', $d['parent_id'], 'Parent account') : null;
        if ($parent && (!$parent['isGroup'] || $parent['type'] !== $d['type'])) {
            throw ValidationException::field('parent_id', 'The parent must be a group account of the same type.');
        }
        $map = ['uq_tenant_code' => ['code', 'This account code is already used.']];
        $doc = ['code' => $d['code'], 'name' => $d['name'], 'type' => $d['type'], 'parentId' => $parent['_id'] ?? null,
                'isGroup' => (bool)($d['is_group'] ?? false), 'isActive' => (bool)($d['is_active'] ?? true), 'description' => $d['description'] ?? null];
        if ($old) {
            $posted = $this->db()->exists('journalEntries', ['tenantId' => $this->tid(), 'lines.accountId' => $old['_id']]);
            if ($posted && ($doc['type'] !== $old['type'] || $doc['isGroup'] !== $old['isGroup'])) {
                throw ValidationException::field('type', 'The type of an account with postings cannot change.');
            }
            if ($old['systemKey'] && (!$doc['isActive'] || $doc['type'] !== $old['type'])) {
                throw ValidationException::field('is_active', 'This account is used by automatic postings and must stay active.');
            }
            if ($doc['isGroup'] && !$old['isGroup'] && $posted) {
                throw ValidationException::field('is_group', 'An account with postings cannot become a group.');
            }
            Unique::guard(fn() => $this->db()->updateOne('accounts', ['_id' => $old['_id'], 'tenantId' => $this->tid()], ['$set' => $doc + ['updatedAt' => Database::now()]]), $map);
            Audit::record('accounts', $old['_id'], 'update', $old, $doc + $old);
            ActivityLogger::log('account.updated', "Account {$d['code']} {$d['name']} updated", 'account', $old['_id']);
            return Response::json(null, 'Account saved.');
        }
        $nid = Unique::guard(fn() => $this->db()->insertOne('accounts', $doc + ['tenantId' => $this->tid(), 'systemKey' => null, 'createdAt' => Database::now()]), $map);
        ActivityLogger::log('account.created', "Account {$d['code']} {$d['name']} created", 'account', $nid);
        return Response::json(['id' => (string)$nid], 'Account created.', 201);
    }

    public function deleteAccount(Request $req): Response
    {
        $a = $this->doc('accounts', $req->param('id'), 'Account');
        if ($a['systemKey']) {
            throw HttpException::conflict('System accounts cannot be deleted.');
        }
        if ($this->db()->exists('journalEntries', ['tenantId' => $this->tid(), 'lines.accountId' => $a['_id']])) {
            throw HttpException::conflict('The account has postings. Deactivate it instead.');
        }
        if ($this->db()->exists('accounts', ['tenantId' => $this->tid(), 'parentId' => $a['_id']])) {
            throw HttpException::conflict('The account has sub-accounts.');
        }
        $this->db()->deleteOne('accounts', ['_id' => $a['_id'], 'tenantId' => $this->tid()]);
        ActivityLogger::log('account.deleted', "Account {$a['code']} {$a['name']} deleted", 'account', $a['_id']);
        return Response::json(null, 'Account deleted.');
    }

    // ================================================================ journals
    public function journals(Request $req): Response
    {
        $m = [];
        $types = ['manual', 'sale', 'customer_payment', 'goods_receipt', 'supplier_invoice', 'supplier_payment', 'payroll', 'payroll_payment',
                  'stock_adjustment', 'income', 'expense', 'reversal', 'opening'];
        if (($s = $this->filter($req, 'source')) && in_array($s, $types, true)) {
            $m['source.type'] = $s;
        }
        if ($a = Database::id($this->filter($req, 'account'))) {
            $m['lines.accountId'] = $a;
        }
        if ($r = (new ListQuery($req->query(), ['d' => 'date'], 'd'))->range()) {
            $m['date'] = $r;
        }
        return $this->search('number', 'description', 'party', 'source.number')->paged($req, 'journalEntries',
            ['date' => 'date', 'number' => 'number', 'amount' => 'totals.debit'], 'date', 'desc', $m,
            [['$project' => ['number' => 1, 'date' => 1, 'description' => 1, 'source' => 1, 'status' => 1, 'totals' => 1, 'party' => 1, 'lines' => ['$size' => '$lines']]]]);
    }

    public function journal(Request $req): Response
    {
        $je = $this->doc('journalEntries', $req->param('id'), 'Journal entry');
        $rev = $this->db()->findOne('journalEntries', ['tenantId' => $this->tid(), 'source.type' => 'reversal', 'source.id' => $je['_id']], ['projection' => ['number' => 1]]);
        $by = !empty($je['createdBy']) ? $this->db()->findById('users', $je['createdBy'], [], ['projection' => ['name' => 1]]) : null;
        return Response::json(self::plain(['entry' => $je, 'reversedBy' => $rev, 'createdByName' => $by['name'] ?? null]));
    }

    public function createJournal(Request $req): Response
    {
        $d = Validator::make($req->body(), ['date' => 'required|date', 'description' => 'required|string|max:255', 'reference' => 'nullable|string|max:60']);
        $lines = Validator::rows($req->input('lines'), 'lines', ['account_id' => 'required|string|max:24', 'debit' => 'nullable|decimal|min:0|max:10000000000',
            'credit' => 'nullable|decimal|min:0|max:10000000000', 'memo' => 'nullable|string|max:255'], 2, 100);
        $this->notFuture($d['date']);
        $post = [];
        foreach ($lines as $i => $l) {
            $dr = Database::cents($l['debit'] ?? 0);
            $cr = Database::cents($l['credit'] ?? 0);
            if (($dr > 0) === ($cr > 0)) {
                throw ValidationException::field("lines.$i.debit", 'Line ' . ($i + 1) . ': enter either a debit or a credit.');
            }
            $post[] = [Ledger::account($l['account_id'], "lines.$i.account_id"), $dr, $cr, $l['memo'] ?? null];
        }
        $id = $this->db()->transaction(fn() => Ledger::post(Database::date($d['date'] . ' 12:00:00'), $d['description'], 'manual', $post, ['reference' => $d['reference'] ?? null]));
        $je = $this->db()->findById('journalEntries', $id, [], ['projection' => ['number' => 1]]);
        ActivityLogger::log('journal.posted', "Manual journal {$je['number']} posted: {$d['description']}", 'journal', $id);
        return Response::json(['id' => (string)$id, 'number' => $je['number']], "Journal {$je['number']} posted.", 201);
    }

    /** Reverse a manual/income/expense entry with a mirror entry (posted entries are never edited or deleted). */
    public function reverseJournal(Request $req): Response
    {
        $je = $this->doc('journalEntries', $req->param('id'), 'Journal entry');
        if (!in_array($je['source']['type'], ['manual', 'income', 'expense'], true)) {
            throw HttpException::conflict('Automatic postings are reversed by cancelling their document (order, receipt, payroll), not here.');
        }
        $id = $this->db()->transaction(function (Database $db) use ($je) {
            if ($db->exists('journalEntries', ['tenantId' => $this->tid(), 'source.type' => 'reversal', 'source.id' => $je['_id']])) {
                throw HttpException::conflict('This entry has already been reversed.');
            }
            return Sales::reverse($je['_id'], "Reversal of {$je['number']}: {$je['description']}");
        });
        ActivityLogger::log('journal.reversed', "Journal {$je['number']} reversed", 'journal', $je['_id']);
        return Response::json(['id' => (string)$id], 'Entry reversed.', 201);
    }

    /** Record income or an expense paid/received in cash or by bank (two-line entry). */
    public function transaction(Request $req): Response
    {
        $kind = (string)$req->param('kind');
        if (!in_array($kind, ['income', 'expense'], true)) {
            throw HttpException::notFound('Page');
        }
        $d = Validator::make($req->body(), ['account_id' => 'required|string|max:24', 'amount' => 'required|decimal|gt:0|max:10000000000',
            'method' => 'required|in:cash,bank_transfer,cheque,card', 'date' => 'required|date', 'party' => 'nullable|string|max:150',
            'description' => 'required|string|max:255', 'reference' => 'nullable|string|max:60'], ['account_id' => 'account']);
        $this->notFuture($d['date']);
        $acct = Ledger::account($d['account_id']);
        if ($acct['type'] !== ($kind === 'income' ? 'revenue' : 'expense')) {
            throw ValidationException::field('account_id', $kind === 'income' ? 'Choose a revenue account.' : 'Choose an expense account.');
        }
        $amt = Database::cents($d['amount']);
        $cash = Ledger::forMethod($d['method']);
        $r = $this->db()->transaction(function (Database $db) use ($kind, $d, $acct, $amt, $cash) {
            $no = $db->nextNumber($this->tid(), $kind === 'income' ? 'INC' : 'EXP');
            $lines = $kind === 'income' ? [[$cash, $amt, 0], [$acct, 0, $amt]] : [[$acct, $amt, 0], [$cash, 0, $amt]];
            $id = Ledger::post(Database::date($d['date'] . ' 12:00:00'), $d['description'], $kind, $lines, ['number' => $no, 'party' => $d['party'] ?? null, 'reference' => $d['reference'] ?? null]);
            return [$id, $no];
        });
        ActivityLogger::log("finance.$kind", ucfirst($kind) . " {$r[1]}: " . number_format($amt / 100, 2) . " — {$d['description']}", 'journal', $r[0]);
        return Response::json(['id' => (string)$r[0], 'number' => $r[1]], ucfirst($kind) . " {$r[1]} recorded.", 201);
    }

    private function notFuture(string $date): void
    {
        if ($date > date('Y-m-d')) {
            throw ValidationException::field('date', 'The date cannot be in the future.');
        }
    }

    // ================================================================= reports
    /** General ledger of one account with a running balance ($setWindowFields). */
    public function ledger(Request $req): Response
    {
        $a = $this->doc('accounts', $req->param('id'), 'Account');
        $q = new ListQuery($req->query(), ['d' => 'date'], 'd');
        $from = is_string($req->query('from')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('from')) ? $req->query('from') : date('Y-m-01', strtotime('-2 months'));
        $to = is_string($req->query('to')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('to')) ? $req->query('to') : date('Y-m-d');
        $sign = in_array($a['type'], ['asset', 'expense'], true) ? 1 : -1;
        $opening = $this->db()->aggregate('journalEntries', [
            ['$match' => ['tenantId' => $this->tid(), 'status' => 'posted', 'lines.accountId' => $a['_id'], 'date' => ['$lt' => Database::date("$from 00:00:00")]]],
            ['$unwind' => '$lines'], ['$match' => ['lines.accountId' => $a['_id']]],
            ['$group' => ['_id' => null, 'd' => ['$sum' => '$lines.debit'], 'c' => ['$sum' => '$lines.credit']]],
        ]);
        $open = $sign * (Database::cents($opening[0]['d'] ?? 0) - Database::cents($opening[0]['c'] ?? 0));
        $rows = $this->db()->aggregate('journalEntries', [
            ['$match' => ['tenantId' => $this->tid(), 'status' => 'posted', 'lines.accountId' => $a['_id'],
                          'date' => ['$gte' => Database::date("$from 00:00:00"), '$lte' => Database::date("$to 23:59:59")]]],
            ['$unwind' => '$lines'], ['$match' => ['lines.accountId' => $a['_id']]],
            ['$project' => ['number' => 1, 'date' => 1, 'description' => 1, 'party' => 1, 'source' => 1, 'debit' => '$lines.debit', 'credit' => '$lines.credit', 'memo' => '$lines.memo',
                            'net' => ['$multiply' => [$sign, ['$subtract' => ['$lines.debit', '$lines.credit']]]]]],
            ['$setWindowFields' => ['sortBy' => ['date' => 1, 'number' => 1], 'output' => ['running' => ['$sum' => '$net', 'window' => ['documents' => ['unbounded', 'current']]]]]],
            ['$limit' => 2000],
        ]);
        $plain = self::plain($rows);
        foreach ($plain as &$r) {
            $r['balance'] = number_format(($open + Database::cents($r['running'])) / 100, 2, '.', '');
        }
        unset($r);
        $closing = $open + ($rows ? Database::cents(end($rows)['running']) : 0);
        return Response::json(['account' => self::plain($a), 'from' => $from, 'to' => $to, 'opening' => number_format($open / 100, 2, '.', ''),
                               'closing' => number_format($closing / 100, 2, '.', ''), 'rows' => $plain]);
    }

    /** Trial balance as of a date (net debit or credit per postable account). */
    public function trialBalance(Request $req): Response
    {
        $asOf = is_string($req->query('as_of')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('as_of')) ? $req->query('as_of') : date('Y-m-d');
        $sums = $this->sums(['$lte' => Database::date("$asOf 23:59:59")]);
        $rows = [];
        $td = $tc = 0;
        foreach ($this->db()->find('accounts', ['tenantId' => $this->tid(), 'isGroup' => false], ['sort' => ['code' => 1]]) as $a) {
            [$d, $c] = $sums[(string)$a['_id']] ?? [0, 0];
            if ($d === 0 && $c === 0) {
                continue;
            }
            $net = $d - $c;
            $rows[] = ['id' => (string)$a['_id'], 'code' => $a['code'], 'name' => $a['name'], 'type' => $a['type'],
                       'debit' => $net > 0 ? number_format($net / 100, 2, '.', '') : '0.00', 'credit' => $net < 0 ? number_format(-$net / 100, 2, '.', '') : '0.00'];
            $td += max(0, $net);
            $tc += max(0, -$net);
        }
        return Response::json(['asOf' => $asOf, 'rows' => $rows, 'totalDebit' => number_format($td / 100, 2, '.', ''), 'totalCredit' => number_format($tc / 100, 2, '.', ''), 'balanced' => $td === $tc]);
    }

    public function profitLoss(Request $req): Response
    {
        $from = is_string($req->query('from')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('from')) ? $req->query('from') : date('Y-01-01');
        $to = is_string($req->query('to')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('to')) ? $req->query('to') : date('Y-m-d');
        $sums = $this->sums(['$gte' => Database::date("$from 00:00:00"), '$lte' => Database::date("$to 23:59:59")]);
        $sec = ['revenue' => [], 'expense' => []];
        $tot = ['revenue' => 0, 'expense' => 0];
        foreach ($this->db()->find('accounts', ['tenantId' => $this->tid(), 'isGroup' => false, 'type' => ['$in' => ['revenue', 'expense']]], ['sort' => ['code' => 1]]) as $a) {
            [$d, $c] = $sums[(string)$a['_id']] ?? [0, 0];
            $v = self::natural($a['type'], $d, $c);
            if ($v === 0) {
                continue;
            }
            $sec[$a['type']][] = ['code' => $a['code'], 'name' => $a['name'], 'amount' => number_format($v / 100, 2, '.', ''), 'id' => (string)$a['_id']];
            $tot[$a['type']] += $v;
        }
        $cogs = 0;
        foreach ($sec['expense'] as $e) {
            if ($e['id'] === (string)Ledger::system('COGS')['_id']) {
                $cogs = Database::cents($e['amount']);
            }
        }
        $f = fn($c) => number_format($c / 100, 2, '.', '');
        return Response::json(['from' => $from, 'to' => $to, 'revenue' => $sec['revenue'], 'expenses' => $sec['expense'],
            'totalRevenue' => $f($tot['revenue']), 'totalExpenses' => $f($tot['expense']), 'grossProfit' => $f($tot['revenue'] - $cogs),
            'netProfit' => $f($tot['revenue'] - $tot['expense'])]);
    }

    public function balanceSheet(Request $req): Response
    {
        $asOf = is_string($req->query('as_of')) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $req->query('as_of')) ? $req->query('as_of') : date('Y-m-d');
        $sums = $this->sums(['$lte' => Database::date("$asOf 23:59:59")]);
        $sec = ['asset' => [], 'liability' => [], 'equity' => []];
        $tot = ['asset' => 0, 'liability' => 0, 'equity' => 0, 'revenue' => 0, 'expense' => 0];
        foreach ($this->db()->find('accounts', ['tenantId' => $this->tid(), 'isGroup' => false], ['sort' => ['code' => 1]]) as $a) {
            [$d, $c] = $sums[(string)$a['_id']] ?? [0, 0];
            $v = self::natural($a['type'], $d, $c);
            $tot[$a['type']] += $v;
            if ($v !== 0 && isset($sec[$a['type']])) {
                $sec[$a['type']][] = ['code' => $a['code'], 'name' => $a['name'], 'amount' => number_format($v / 100, 2, '.', '')];
            }
        }
        $earnings = $tot['revenue'] - $tot['expense'];
        $sec['equity'][] = ['code' => '', 'name' => 'Current earnings (revenue − expenses)', 'amount' => number_format($earnings / 100, 2, '.', '')];
        $f = fn($c) => number_format($c / 100, 2, '.', '');
        $le = $tot['liability'] + $tot['equity'] + $earnings;
        return Response::json(['asOf' => $asOf, 'assets' => $sec['asset'], 'liabilities' => $sec['liability'], 'equity' => $sec['equity'],
            'totalAssets' => $f($tot['asset']), 'totalLiabilities' => $f($tot['liability']), 'totalEquity' => $f($tot['equity'] + $earnings),
            'totalLiabilitiesEquity' => $f($le), 'balanced' => $tot['asset'] === $le]);
    }
}
