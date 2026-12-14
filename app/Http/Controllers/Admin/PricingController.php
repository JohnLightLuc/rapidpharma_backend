<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\Subscription;
use App\Support\Plans;
use App\Support\RechargeSettings;
use App\Support\ReservationSettings;
use App\Support\SearchSettings;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Tarification (module `tarifs`). Les montants s'appliquent aux nouvelles opérations :
 * une réservation ou un abonnement garde le prix payé.
 */
class PricingController extends Controller
{
    public function show(): JsonResponse
    {
        $data = $this->current();
        $active = Subscription::where('status', 'active')->whereDate('starts_at', '<=', today())->whereDate('ends_at', '>=', today())
            ->toBase()->selectRaw('plan, count(distinct client_id) as n')->groupBy('plan')->pluck('n', 'plan');
        $labels = config('rapidpharma.plan_services');
        foreach (Plans::all() as $key => $plan) {
            $data['plans'][$key] += ['subscribers' => (int) ($active[$key] ?? 0), 'active' => $plan['active'], 'services' => array_map(fn ($s) => $labels[$s] ?? $s, $plan['services'])];
        }

        return response()->json(['data' => $data]);
    }

    public function update(Request $request): JsonResponse
    {
        $plans = array_keys(Plans::all());
        $data = $request->validate([
            'search_price' => ['required', 'integer', 'min:0', 'max:10000'],
            'recharge_min' => ['sometimes', 'integer', 'min:100', 'max:'.config('rapidpharma.recharge.max')],
            'reservation' => ['required', 'array:enabled,fee,pharmacy_share,hold_hours'],
            'reservation.enabled' => ['required', 'boolean'],
            'reservation.fee' => ['required', 'integer', 'min:0', 'max:10000'], // montant fixe, jamais un pourcentage
            'reservation.pharmacy_share' => ['required', 'integer', 'min:0', 'max:100'],
            'reservation.hold_hours' => ['required', 'integer', 'min:1', 'max:48'],
            'plans' => ['required', 'array:'.implode(',', $plans)],
            ...collect($plans)->mapWithKeys(fn ($p) => ["plans.{$p}.price" => ['required', 'integer', 'min:0', 'max:1000000']])->all(),
        ]);
        $admin = $request->user();
        $before = $this->current();

        DB::transaction(function () use ($data, $admin) {
            $put = fn (string $key, mixed $value) => Setting::updateOrCreate(['key' => $key], ['value' => $value, 'updated_by' => $admin->id]);
            $put('search_price', (int) $data['search_price']);
            if (isset($data['recharge_min'])) {
                $put('recharge_min', (int) $data['recharge_min']);
            }
            $put('reservation', array_map('intval', $data['reservation']));
            foreach ($data['plans'] as $key => $p) {
                Plans::put($key, ['price' => (int) $p['price']]); // les autres réglages de la formule sont gardés
            }
        });
        $after = $this->current();
        [$was, $now] = [$this->flat($before), $this->flat($after)];
        $admin->audit('Tarification modifiée', null, ['before' => array_diff_assoc($was, $now), 'after' => array_diff_assoc($now, $was)]);

        return response()->json(['data' => $after]);
    }

    private function current(): array
    {
        return [
            'search_price' => SearchSettings::price(),
            'recharge_min' => RechargeSettings::all()['min'],
            'reservation' => ReservationSettings::all(),
            'plans' => collect(Plans::all())->map(fn (array $p) => ['label' => $p['label'], 'price' => $p['price'], 'months' => $p['months']])->all(),
        ];
    }

    /** Valeurs aplaties, pour ne garder au journal que ce qui a changé. */
    private function flat(array $values): array
    {
        return collect($values)->dot()->except(collect($values['plans'])->keys()->flatMap(fn ($k) => ["plans.{$k}.label", "plans.{$k}.months"])->all())->all();
    }
}
