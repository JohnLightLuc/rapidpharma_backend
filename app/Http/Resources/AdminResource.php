<?php

namespace App\Http\Resources;

use App\Models\Admin;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Admin */
class AdminResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'name' => $this->name,
            'email' => $this->email,
            'phone' => $this->phone,
            'role' => $this->role,
            'role_label' => config("roles.{$this->role}.label"),
            'status' => $this->status,
            'last_login_at' => $this->last_login_at?->toIso8601String(),
            'invite_expires_at' => $this->invite_expires_at?->toIso8601String(),
            'access' => (object) $this->access(),
        ];
    }
}
