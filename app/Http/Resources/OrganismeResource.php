<?php

namespace App\Http\Resources;

use App\Models\Organisme;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Organisme */
class OrganismeResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return ['id' => $this->id, 'name' => $this->name, 'sigle' => $this->sigle, 'type' => $this->type, 'is_new' => $this->status === 'new'];
    }
}
