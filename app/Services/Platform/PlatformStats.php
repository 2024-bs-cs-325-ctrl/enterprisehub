<?php
declare(strict_types=1);

namespace App\Services\Platform;

use App\Core\Database;
use MongoDB\BSON\UTCDateTime;

/**
 * Platform-level statistics for the super-administrator dashboard. Uses only
 * platform data (companies, subscriptions, users, sign-ins) — never a
 * company's business records.
 */
final class PlatformStats
{
    public function overview(): array
    {
        $db = Database::instance();
        $tz = date_default_timezone_get();

        // one round-trip: status counts, MRR, plan mix and registrations ($facet)
        $f = $db->aggregate('tenants', [['$facet' => [
            'status' => [['$group' => ['_id' => '$status', 'n' => ['$sum' => 1]]]],
            'mrr'    => [['$match' => ['status' => 'active']], ['$group' => ['_id' => null, 'v' => ['$sum' => '$subscription.priceMonthly']]]],
            'plans'  => [['$match' => ['status' => ['$in' => ['active', 'suspended']]]],
                         ['$group' => ['_id' => '$subscription.planName', 'n' => ['$sum' => 1]]], ['$sort' => ['n' => -1]]],
            'months' => [['$match' => ['createdAt' => ['$gte' => new UTCDateTime(strtotime('first day of -11 months midnight') * 1000)]]],
                         ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m', 'date' => '$createdAt', 'timezone' => $tz]], 'n' => ['$sum' => 1]]]],
        ]]])[0];

        $status = array_column($f['status'], 'n', '_id');
        $months = [];
        for ($i = 11; $i >= 0; $i--) {
            $months[date('Y-m', strtotime("first day of -$i months"))] = 0;
        }
        foreach ($f['months'] as $m) {
            if (isset($months[$m['_id']])) {
                $months[$m['_id']] = $m['n'];
            }
        }

        // daily sign-ins of the last 30 days (from the activity log)
        $since = new UTCDateTime(strtotime('-29 days midnight') * 1000);
        $logins = array_column($db->aggregate('activityLogs', [
            ['$match' => ['createdAt' => ['$gte' => $since], 'action' => 'auth.login']],
            ['$group' => ['_id' => ['$dateToString' => ['format' => '%Y-%m-%d', 'date' => '$createdAt', 'timezone' => $tz]], 'n' => ['$sum' => 1]]],
        ]), 'n', '_id');
        $days = [];
        for ($i = 29; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $days[$d] = $logins[$d] ?? 0;
        }

        $mrr = Database::cents($f['mrr'][0]['v'] ?? 0);
        $pending = $db->find('tenants', ['status' => 'pending'], ['sort' => ['createdAt' => 1], 'limit' => 10,
            'projection' => ['name' => 1, 'slug' => 1, 'email' => 1, 'createdAt' => 1, 'subscription.planName' => 1, 'address.country' => 1]]);

        return [
            'counts' => [
                'total' => array_sum($status), 'active' => $status['active'] ?? 0, 'pending' => $status['pending'] ?? 0,
                'suspended' => $status['suspended'] ?? 0, 'rejected' => $status['rejected'] ?? 0,
                'users' => $db->count('users'),
                'activeUsers30d' => $db->count('users', ['status' => 'active', 'lastLoginAt' => ['$gte' => $since]]),
            ],
            'mrr' => number_format($mrr / 100, 2, '.', ''), 'arr' => number_format($mrr * 12 / 100, 2, '.', ''),
            'plans' => array_map(fn($p) => ['plan' => $p['_id'] ?? 'Unknown', 'companies' => $p['n']], $f['plans']),
            'registrations' => ['labels' => array_keys($months), 'values' => array_values($months)],
            'logins' => ['labels' => array_keys($days), 'values' => array_values($days)],
            'pending' => Database::plain($pending),
        ];
    }
}
