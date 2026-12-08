<?php

namespace App\Http\Controllers\Client\Health;

use App\Http\Resources\Health\CabinetItemResource;
use App\Models\CabinetItem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Support\Carbon;

/** Boîte à pharmacie. */
class CabinetController extends HealthController
{
    /** Par date de péremption ; les produits sans date à la fin. */
    public function index(Request $request): AnonymousResourceCollection
    {
        return CabinetItemResource::collection($this->items($request)->orderByRaw('expires_on is null')->orderBy('expires_on')->orderBy('id')->get());
    }

    protected function items(Request $request): HasMany
    {
        return $request->user()->cabinetItems();
    }

    protected function resource(Model $item): CabinetItemResource
    {
        return new CabinetItemResource($item);
    }

    /** @param  ?CabinetItem  $item */
    protected function data(Request $request, ?Model $item): array
    {
        $data = $request->validate($this->productRules() + [
            'quantity' => ['required', 'integer', 'between:1,9999'],
            'expires_on' => ['nullable', 'date_format:Y-m'],
            'alert_days' => ['nullable', 'integer', 'in:0,7,30,90'],
        ], ['expires_on.date_format' => 'Entrez un mois au format AAAA-MM.']);

        // Le mois imprimé sur la boîte est compris : le produit est bon jusqu'au dernier jour.
        $expires = isset($data['expires_on']) ? Carbon::createFromFormat('!Y-m', $data['expires_on'])->endOfMonth()->startOfDay() : null;
        $alert = $expires && ($data['alert_days'] ?? 0) ? $expires->copy()->subDays((int) $data['alert_days']) : null;
        $same = $item && ($alert ? $item->alert_on?->equalTo($alert) : $item->alert_on === null);
        unset($data['alert_days']);

        return ['expires_on' => $expires, 'alert_on' => $alert] + $data + ['dosage' => null, 'dosage_unit' => null] + ($same ? [] : ['alerted_at' => null]);
    }
}
