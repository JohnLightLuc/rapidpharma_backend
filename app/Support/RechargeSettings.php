<?php

namespace App\Support;

use App\Models\Setting;

/** Recharge du porte-monnaie : limites de config/rapidpharma.php, montant minimal réglable au back office (settings, clé recharge_min). */
class RechargeSettings
{
    /** @return array{min: int, max: int, methods: array<string, string>} */
    public static function all(): array
    {
        $limits = config('rapidpharma.recharge');
        $limits['min'] = (int) Setting::get('recharge_min', $limits['min']);

        return $limits;
    }
}
