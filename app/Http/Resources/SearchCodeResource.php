<?php

namespace App\Http\Resources;

use App\Models\SearchCode;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Code vu par la pharmacie qui l'a remis.
 *
 * @mixin SearchCode
 */
class SearchCodeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'channel' => $this->channel,
            'issued_by' => $this->issuer?->name,
            'issued_at' => $this->issued_at->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'state' => match (true) {
                $this->used_at !== null => 'used',
                $this->searches()->running()->exists() => 'searching',
                $this->expires_at->isPast() => 'expired',
                default => 'unused',
            },
        ];
    }
}
