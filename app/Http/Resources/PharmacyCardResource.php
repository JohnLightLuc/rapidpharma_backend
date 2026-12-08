<?php

namespace App\Http\Resources;

use App\Models\Pharmacy;
use App\Support\Geo;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pharmacie vue par un patient ; horaires, services et assurances ne sont joints que dans la fiche.
 *
 * @mixin Pharmacy
 */
class PharmacyCardResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $located = $this->lat !== null && $this->lng !== null;
        $mine = $request->user()->organismes->modelKeys();

        return [
            'code' => $this->code,
            'name' => $this->name,
            'ville' => $this->ville,
            'commune' => $this->commune,
            'quartier' => $this->quartier,
            'address' => $this->address,
            'landmark' => $this->landmark,
            'phone' => $this->phone,
            'mobile' => $this->mobile,
            'lat' => $located ? (float) $this->lat : null,
            'lng' => $located ? (float) $this->lng : null,
            'distance_km' => $located && $request->filled('lat') ? round(Geo::distance((float) $request->query('lat'), (float) $request->query('lng'), (float) $this->lat, (float) $this->lng), 1) : null,
            'garde_until' => $this->currentGarde?->ends_at->toIso8601String(),
            'opening' => $this->opening(),
            'accepts_mine' => $this->organismes->whereIn('id', $mine)->pluck('name')->values(),
            $this->mergeWhen($request->route('code') !== null, fn () => [
                'hours' => $this->orderedHours(),
                'services' => array_values(array_intersect_key(config('rapidpharma.services'), array_flip($this->services ?? []))),
                'organismes' => $this->organismes->pluck('name'),
                'organismes_updated_at' => $this->organismes_updated_at?->toIso8601String(),
            ]),
        ];
    }
}
