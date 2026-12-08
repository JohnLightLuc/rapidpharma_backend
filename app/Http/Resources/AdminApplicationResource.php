<?php

namespace App\Http\Resources;

use App\Models\Pharmacy;
use App\Models\PharmacyDocument;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/**
 * Dossier vu par le back office ; les pièces ne sont jointes que dans le détail.
 *
 * @mixin Pharmacy
 */
class AdminApplicationResource extends PharmacyApplicationResource
{
    public function toArray(Request $request): array
    {
        $detail = $this->resource->relationLoaded('documents');

        return [
            ...$this->information(),
            $this->mergeWhen($detail, fn () => [
                'titulaire_phone' => $this->titulaireAccount?->phone,
                'titulaire_email' => $this->titulaireAccount?->email,
                'documents' => $this->documents->map(fn (PharmacyDocument $document) => $document->only('type', 'check') + ['url' => Storage::temporaryUrl($document->path, now()->addMinutes(15))]),
                'same_agrement' => Pharmacy::where('agrement', $this->agrement)->whereKeyNot($this->id)->get(['code', 'name', 'status']),
            ]),
        ];
    }
}
