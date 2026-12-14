<?php

namespace App\Http\Resources;

use App\Http\Requests\Pharmacy\ApplicationRequest;
use App\Models\Pharmacy;
use App\Models\PharmacyDocument;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Pharmacy */
class PharmacyApplicationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return $this->information() + [
            'documents' => $this->documents->sortBy(fn (PharmacyDocument $d) => array_search($d->type, ApplicationRequest::DOCUMENTS, true))->values()
                ->map(fn (PharmacyDocument $document) => $document->only('type', 'check', 'note') + ['sent' => $document->path !== null]),
        ];
    }

    protected function information(): array
    {
        return [
            'code' => $this->code,
            'status' => $this->status,
            'review_note' => $this->review_note,
            'submitted_at' => $this->created_at->toIso8601String(),
            'validated_at' => $this->validated_at?->toIso8601String(),
            'name' => $this->name,
            'agrement' => $this->agrement,
            'rccm' => $this->rccm,
            'ville' => $this->ville,
            'commune' => $this->commune,
            'quartier' => $this->quartier,
            'address' => $this->address,
            'phone' => $this->phone,
            'email' => $this->email,
            'lat' => (float) $this->lat,
            'lng' => (float) $this->lng,
            'titulaire' => $this->titulaire,
            'titulaire_ordre' => $this->titulaire_ordre,
        ];
    }
}
