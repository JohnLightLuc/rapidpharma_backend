<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Pharmacy;
use App\Models\Setting;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Paramètres de recherche (module `params`). Les valeurs par défaut sont dans config/rapidpharma.php. */
class ParamsController extends Controller
{
    public function show(): JsonResponse
    {
        $setting = Setting::find('search_params');

        return response()->json(['data' => [
            'values' => ($setting?->value ?? []) + config('rapidpharma.search'),
            'defaults' => config('rapidpharma.search'),
            'updated_at' => $setting?->updated_at?->toIso8601String(),
            // Officines actives, pour montrer combien un rayon en couvre autour d'un point.
            'pharmacies' => Pharmacy::where('status', 'active')->whereNotNull('lat')->get(['lat', 'lng', 'commune'])
                ->map(fn (Pharmacy $p) => ['lat' => (float) $p->lat, 'lng' => (float) $p->lng, 'commune' => $p->commune]),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $data = $request->validate([
            'radius_default' => ['required', 'numeric', 'min:0.5', 'max:20'],
            'radius_max' => ['required', 'numeric', 'gte:radius_default', 'max:30'],
            'response_timeout' => ['required', 'integer', 'min:5', 'max:240'],
            'code_validity_hours' => ['required', 'integer', 'min:1', 'max:72'],
            'unanswered_alert_after' => ['required', 'integer', 'min:1', 'max:50'],
        ]);
        $data['radius_default'] = (float) $data['radius_default'];
        $data['radius_max'] = (float) $data['radius_max'];
        $before = Setting::get('search_params', []) + config('rapidpharma.search');

        Setting::updateOrCreate(['key' => 'search_params'], ['value' => $data, 'updated_by' => $request->user()->id]);
        $request->user()->audit('Paramètres de recherche modifiés', null, ['before' => array_diff_assoc($before, $data), 'after' => array_diff_assoc($data, $before)]);

        return $this->show();
    }
}
