<?php

namespace App\Support;

use App\Models\Setting;

/** Paramètres de recherche : valeurs de config/rapidpharma.php, remplacées par celles du back office. */
class SearchSettings
{
    public static function get(string $key): int|float
    {
        return (Setting::get('search_params', []) + config('rapidpharma.search'))[$key];
    }

    public static function price(): int
    {
        return (int) Setting::get('search_price', config('rapidpharma.search_price'));
    }
}
