<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\Database;

/** Active subscription plans in the shape used by the public pages and /api/plans. */
final class PlanCatalog
{
    public static function active(): array
    {
        $plans = Database::instance()->find('plans', ['isActive' => true], ['sort' => ['priceMonthly' => 1]]);
        return array_map(fn($p) => [
            'code'           => $p['code'],
            'name'           => $p['name'],
            'description'    => $p['description'] ?? null,
            'price_monthly'  => (string)$p['priceMonthly'],
            'max_users'      => $p['limits']['users'],
            'max_employees'  => $p['limits']['employees'],
            'max_warehouses' => $p['limits']['warehouses'],
        ], $plans);
    }
}
