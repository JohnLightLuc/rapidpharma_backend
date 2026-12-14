<?php

namespace App\Http\Resources;

use App\Models\PharmacyUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PharmacyUser */
class PharmacyUserResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'phone' => $this->phone,
            'email' => $this->email,
            'role' => $this->role,
            'job_title' => $this->job_title,
            'rights' => $this->grantedRights(),
            'pharmacy' => [
                'code' => $this->pharmacy->code,
                'name' => $this->pharmacy->name,
                'status' => $this->pharmacy->status,
                'review_note' => $this->pharmacy->review_note,
                'available' => $this->pharmacy->available,
                'commune' => $this->pharmacy->commune,
                'quartier' => $this->pharmacy->quartier,
            ],
        ];
    }
}
