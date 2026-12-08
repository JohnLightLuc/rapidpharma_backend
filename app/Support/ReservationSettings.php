<?php

namespace App\Support;

use App\Models\Setting;

/** Paramètres de réservation : valeurs de config/rapidpharma.php, remplacées par celles du back office. */
class ReservationSettings
{
    /** @return array{enabled: bool, fee: int, pharmacy_share: int, hold_hours: int} */
    public static function all(): array
    {
        $values = Setting::get('reservation', []) + config('rapidpharma.reservation');

        return [
            'enabled' => (bool) $values['enabled'],
            'fee' => (int) $values['fee'],
            'pharmacy_share' => (int) $values['pharmacy_share'],
            'hold_hours' => (int) $values['hold_hours'],
        ];
    }
}
