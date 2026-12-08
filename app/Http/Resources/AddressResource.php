<?php

namespace App\Http\Resources;

use App\Models\ClientAddress;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin ClientAddress */
class AddressResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            ...$this->only('id', 'type', 'label', 'line', 'commune', 'info', 'is_default'),
            'lat' => $this->lat === null ? null : (float) $this->lat,
            'lng' => $this->lng === null ? null : (float) $this->lng,
        ];
    }
}
