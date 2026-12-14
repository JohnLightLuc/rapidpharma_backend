<?php

namespace App\Http\Resources;

use App\Models\PharmacyUser;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PharmacyUser */
class TeamMemberResource extends JsonResource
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
            'active' => $this->active,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'last_device' => $this->last_device,
        ];
    }
}
