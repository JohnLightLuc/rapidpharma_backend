<?php

namespace App\Http\Resources;

use App\Models\Client;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/** @mixin Client */
class ClientResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->public_id,
            'phone' => $this->phone,
            'nom' => $this->nom,
            'prenoms' => $this->prenoms,
            'email' => $this->email,
            'birth_date' => $this->birth_date?->toDateString(),
            'blood_group' => $this->blood_group,
            'wallet' => $this->wallet,
            'subscription' => ($subscription = $this->activeSubscription()) ? new SubscriptionResource($subscription) : null,
            // Adresse signée, valable 1 à 2 h et stable pendant une heure pour profiter du cache de l'application.
            'avatar_url' => $this->avatar_path ? Storage::temporaryUrl($this->avatar_path, now()->startOfHour()->addHours(2)) : null,
            'notify_searches' => $this->notify_searches,
            'notify_health' => $this->notify_health,
            'notify_subscription' => $this->notify_subscription,
            'organismes' => OrganismeResource::collection($this->organismes),
        ];
    }
}
