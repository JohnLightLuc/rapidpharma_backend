<?php

namespace App\Http\Resources;

use App\Http\Requests\Pharmacy\ApplicationRequest;
use App\Models\AuditLog;
use App\Models\OfficialPharmacy;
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
                'hours' => $this->hours,
                'documents' => $this->documents->sortBy(fn (PharmacyDocument $d) => array_search($d->type, ApplicationRequest::DOCUMENTS, true))->values()
                    ->map(fn (PharmacyDocument $document) => $document->only('type', 'check', 'note') + ($document->path ? [
                        'url' => Storage::temporaryUrl($document->path, now()->addMinutes(15)),
                        'name' => basename($document->path),
                        'size' => rescue(fn () => Storage::size($document->path), null, false),
                        'uploaded_at' => $document->updated_at?->toIso8601String(),
                    ] : ['url' => null, 'name' => null, 'size' => null, 'uploaded_at' => null])),
                'required_documents' => ApplicationRequest::REQUIRED_DOCUMENTS,
                // Rapprochement avec la liste officielle des officines, par numéro d'autorisation.
                'official' => ($o = OfficialPharmacy::where('agrement', $this->agrement)->first()) ? $o->only('agrement', 'name', 'commune', 'quartier', 'titulaire') : null,
                'official_list_size' => OfficialPharmacy::count(),
                'same_agrement' => Pharmacy::where('agrement', $this->agrement)->whereKeyNot($this->id)->get(['code', 'name', 'status']),
                // Dépôt du dossier, puis chaque action de RapidPharma inscrite au journal.
                'history' => collect([['at' => $this->created_at->toIso8601String(), 'label' => 'Inscription soumise par le titulaire', 'by' => null]])
                    ->concat(AuditLog::with('admin:id,name')->where('target', $this->code)->oldest('id')->limit(30)->get()
                        ->map(fn (AuditLog $log) => ['at' => $log->created_at->toIso8601String(), 'label' => $log->action.(($log->meta['reason'] ?? null) ? ' : '.$log->meta['reason'] : ''), 'by' => $log->admin?->name]))
                    ->values(),
            ]),
        ];
    }
}
