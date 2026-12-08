<?php

namespace App\Http\Resources;

use App\Models\Organisme;
use App\Models\Pharmacy;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Pharmacy */
class PharmacyProfileResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'status' => $this->status,
            'available' => $this->available,
            'ville' => $this->ville,
            'commune' => $this->commune,
            'quartier' => $this->quartier,
            'address' => $this->address,
            'landmark' => $this->landmark,
            'lat' => $this->lat === null ? null : (float) $this->lat,
            'lng' => $this->lng === null ? null : (float) $this->lng,
            'phone' => $this->phone,
            'mobile' => $this->mobile,
            'email' => $this->email,
            // MySQL ne garde pas l'ordre des clés : les jours sont remis dans l'ordre.
            'hours' => $this->hours === null ? null : array_merge(array_fill_keys(Pharmacy::DAYS, null), $this->hours),
            'services' => collect(config('rapidpharma.services'))->map(fn (string $label, string $key) => ['key' => $key, 'label' => $label, 'active' => in_array($key, $this->services ?? [], true)])->values(),
            'organismes' => OrganismeResource::collection($this->organismes()->whereIn('status', Organisme::LISTED)->orderBy('name')->get()),
            'organismes_updated_at' => $this->organismes_updated_at?->toIso8601String(),
            'organismes_updated_by' => $this->organismesUpdatedBy?->name,
            'organismes_to_confirm' => $this->organismesToConfirm(),
        ];
    }
}
