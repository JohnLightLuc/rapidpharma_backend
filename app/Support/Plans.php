<?php

namespace App\Support;

use App\Models\Setting;

/** Formules d'abonnement : celles de config/rapidpharma.php, avec les prix du back office. */
class Plans
{
    /** @return array<string, array{label: string, price: int, months: int, services: list<string>}> */
    public static function all(): array
    {
        $saved = Setting::get('plans', []);

        $plans = config('rapidpharma.plans');
        foreach ($plans as $key => $plan) {
            $plans[$key]['price'] = (int) ($saved[$key]['price'] ?? $plan['price']);
        }

        return $plans;
    }
}
