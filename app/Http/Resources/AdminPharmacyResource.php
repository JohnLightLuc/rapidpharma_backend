<?php

namespace App\Http\Resources;

use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pharmacie validée vue du back office. La fiche (route avec {pharmacy}) ajoute l'équipe, les organismes et les chiffres.
 *
 * @mixin Pharmacy
 */
class AdminPharmacyResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'name' => $this->name,
            'ville' => $this->ville,
            'commune' => $this->commune,
            'quartier' => $this->quartier,
            'status' => $this->status,
            'available' => (bool) $this->available,
            'unanswered_streak' => $this->unanswered_streak,
            'garde_until' => $this->currentGarde?->ends_at->toIso8601String(),
            'box' => $this->box?->code,
            'titulaire' => $this->titulaire,
            'titulaire_phone' => $this->whenLoaded('titulaireAccount', fn () => $this->titulaireAccount?->phone ?? $this->phone),
            'since' => $this->validated_at?->toIso8601String(),
            // Chiffres depuis l'inscription, présents dans la liste.
            'codes' => $this->whenCounted('search_codes'),
            'requests' => $this->whenCounted('dispatches'),
            'answer_rate' => $this->when(isset($this->dispatches_count), fn () => $this->dispatches_count ? (int) round(min($this->responses_count, $this->dispatches_count) / $this->dispatches_count * 100) : null),
            'avg_answer_seconds' => $this->when(isset($this->dispatches_count), fn () => $this->responses_avg_answer_seconds === null ? null : (int) round($this->responses_avg_answer_seconds)),
            $this->mergeWhen($request->route('pharmacy') !== null, fn () => [
                'address' => $this->address,
                'lat' => $this->lat === null ? null : (float) $this->lat,
                'lng' => $this->lng === null ? null : (float) $this->lng,
                'hours' => $this->hours,
                'landmark' => $this->landmark,
                'phone' => $this->phone,
                'mobile' => $this->mobile,
                'email' => $this->email,
                'agrement' => $this->agrement,
                'review_note' => $this->review_note,
                'validated_at' => $this->validated_at?->toIso8601String(),
                'team' => $this->users->map(fn (PharmacyUser $u) => [
                    'name' => $u->name,
                    'role' => $u->role,
                    'active' => (bool) $u->active,
                    'phone' => $u->phone,
                    'last_login_at' => $u->last_login_at?->toIso8601String(),
                ])->values(),
                'organismes' => $this->organismes->pluck('name')->values(),
                'next_garde' => $this->gardeShifts()->where('starts_at', '>', now())->whereRelation('planning', 'status', 'published')->orderBy('starts_at')->first()?->starts_at->toIso8601String(),
            ]),
        ];
    }
}
