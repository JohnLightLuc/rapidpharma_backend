<?php

namespace App\Support;

use App\Models\Setting;

/** Informations de l'entreprise : valeurs de config/rapidpharma.php, remplacées par celles du back office. */
class CompanySettings
{
    /** Valeurs à plat, telles que le back office les règle. */
    public static function values(): array
    {
        return array_intersect_key(Setting::get('company', []), static::defaults()) + static::defaults();
    }

    /** Valeurs par défaut, `{landing}` remplacé par l'adresse de la landing page. */
    public static function defaults(): array
    {
        $landing = config('rapidpharma.landing_url');

        return array_map(fn ($value) => is_string($value) ? str_replace('{landing}', $landing, $value) : $value, config('rapidpharma.company'));
    }

    /** Réponse publique, regroupée pour les applications. */
    public static function public(): array
    {
        $v = static::values();

        return [
            'name' => $v['name'],
            'company' => ['legal_name' => $v['legal_name'], 'rccm' => $v['rccm'], 'address' => $v['address']],
            'contact' => ['email' => $v['email'], 'phone' => $v['phone'], 'whatsapp' => $v['whatsapp'], 'hours' => $v['hours']],
            'social' => ['facebook' => $v['facebook'], 'instagram' => $v['instagram'], 'linkedin' => $v['linkedin']],
            'apps' => [
                'client' => ['ios' => $v['client_ios'], 'android' => $v['client_android']],
                'pharmacy' => ['ios' => $v['pharmacy_ios'], 'android' => $v['pharmacy_android']],
            ],
            'legal' => [
                'terms_url' => $v['terms_url'],
                'privacy_url' => $v['privacy_url'],
                'legal_url' => $v['legal_url'],
                'terms_version' => $v['terms_version'],
            ],
        ];
    }
}
