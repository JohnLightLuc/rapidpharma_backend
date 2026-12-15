<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\CompanySettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Informations de l'entreprise données aux applications (module `params`). Valeurs par défaut : config/rapidpharma.php. */
class CompanyController extends Controller
{
    public function show(): JsonResponse
    {
        return response()->json(['data' => [
            'values' => CompanySettings::values(),
            'defaults' => CompanySettings::defaults(),
            'updated_at' => Setting::find('company')?->updated_at?->toIso8601String(),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $phone = ['nullable', 'string', 'max:30', 'regex:/^\+?[0-9 ]{8,20}$/'];
        $url = ['nullable', 'url:https', 'max:255'];
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'legal_name' => ['required', 'string', 'max:120'],
            'rccm' => ['nullable', 'string', 'max:60'],
            'address' => ['nullable', 'string', 'max:255'],
            'email' => ['required', 'email', 'max:120'],
            'phone' => $phone,
            'whatsapp' => $phone,
            'hours' => ['nullable', 'string', 'max:120'],
            'facebook' => $url,
            'instagram' => $url,
            'linkedin' => $url,
            'client_ios' => $url,
            'client_android' => $url,
            'pharmacy_ios' => $url,
            'pharmacy_android' => $url,
            'terms_url' => ['required', 'url:https', 'max:255'],
            'privacy_url' => ['required', 'url:https', 'max:255'],
            'legal_url' => ['required', 'url:https', 'max:255'],
            'terms_version' => ['required', 'date_format:Y-m-d'],
        ], [
            'phone.regex' => 'Le numéro ne doit contenir que des chiffres, des espaces et un + au début.',
            'whatsapp.regex' => 'Le numéro ne doit contenir que des chiffres, des espaces et un + au début.',
            'url' => 'Le lien doit commencer par https://.',
            'terms_version.date_format' => 'La version des CGU est une date au format AAAA-MM-JJ.',
        ]);
        $before = CompanySettings::values();

        Setting::updateOrCreate(['key' => 'company'], ['value' => $data, 'updated_by' => $request->user()->id]);
        $changed = array_keys(array_diff_assoc(array_map('strval', $data), array_map('strval', $before)));
        if ($changed) {
            $request->user()->audit(
                in_array('terms_version', $changed, true) ? "Informations de l'entreprise modifiées, nouvelle version des CGU" : "Informations de l'entreprise modifiées",
                null,
                ['before' => array_intersect_key($before, array_flip($changed)), 'after' => array_intersect_key($data, array_flip($changed))],
            );
        }

        return $this->show();
    }
}
