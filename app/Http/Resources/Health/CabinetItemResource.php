<?php

namespace App\Http\Resources\Health;

use App\Models\CabinetItem;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin CabinetItem */
class CabinetItemResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...$this->only('id', 'name', 'form', 'dosage', 'dosage_unit', 'quantity'),
            'photo_url' => $this->photoUrl(),
            'state' => $this->state(),
            'expires_on' => $this->expires_on?->toDateString(),
            'alert_on' => $this->alert_on?->toDateString(),
            'alert_days' => $this->alert_on ? (int) $this->alert_on->diffInDays($this->expires_on) : 0,
            'added_on' => $this->created_at->toDateString(),
        ];
    }
}
