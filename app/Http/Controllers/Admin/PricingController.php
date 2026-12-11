<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Plans;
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
        return response()->json(['data' => $this->current()]);
    }

    public function update(Request $request): JsonResponse
    {
        $plans = array_keys(config('rapidpharma.plans'));
        $data = $request->validate([
            'search_price' => ['required', 'integer', 'min:0', 'max:10000'],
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
            $put('reservation', array_map('intval', $data['reservation']));
            $put('plans', collect($data['plans'])->map(fn (array $p) => ['price' => (int) $p['price']])->all());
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
