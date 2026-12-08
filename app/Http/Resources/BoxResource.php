<?php

namespace App\Http\Resources;

use App\Models\CollectionBox;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Box vue par sa pharmacie et par le back office. Son adresse est toujours celle de la pharmacie (RG-81).
 *
 * @mixin CollectionBox
 */
class BoxResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'code' => $this->code,
            'status' => $this->status,
            'qr' => $this->qr_payload,
            'capacity' => $this->capacity,
            'fill' => $this->fill,
            'fill_percent' => $this->fillPercent(),
            'to_empty' => $this->needsEmptying(),
            'deposits_count' => $this->whenCounted('deposits'), // depuis la dernière collecte
            'photo_url' => $this->photoUrl(),
            'description' => $this->description,
            'pharmacy' => [
                ...$this->pharmacy->only('code', 'name', 'status', 'ville', 'commune', 'quartier', 'address', 'landmark'),
                'lat' => $this->pharmacy->lat === null ? null : (float) $this->pharmacy->lat,
                'lng' => $this->pharmacy->lng === null ? null : (float) $this->pharmacy->lng,
            ],
            'installed_at' => $this->installed_at->toIso8601String(),
            'last_collected_at' => $this->last_collected_at?->toIso8601String(),
        ];
    }
}
