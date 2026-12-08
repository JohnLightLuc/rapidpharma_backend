<?php

namespace App\Http\Resources;

use App\Models\SearchDispatch;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Requête reçue par une pharmacie. Ni l'identité du patient ni sa position ne sont transmises.
 *
 * @mixin SearchDispatch
 */
class PatientRequestResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $search = $this->search;
        $running = $search->isRunning();
        // Ordonnance et bon : visibles seulement pendant la recherche.
        $url = fn (?string $path) => $path && $running && $this->state !== 'ignored' ? Storage::temporaryUrl($path, now()->addMinutes(15)->min($search->closes_at)) : null;
        $response = $search->responses->firstWhere('pharmacy_id', $this->pharmacy_id);

        return [
            'id' => $this->id,
            'code' => $search->code->code,
            'state' => ! $running && in_array($this->state, SearchDispatch::OPEN, true) ? 'expired' : $this->state,
            'mode' => $search->mode,
            'products' => $search->products ?? [],
            'photo_url' => $url($search->media_path),
            'zone' => $search->zone_label,
            'distance_km' => $this->distance_km,
            'coverage' => $search->with_coverage ? [
                'kind' => $search->coverage_kind,
                'organisme' => $search->organisme?->name,
                'voucher_number' => $search->voucher_number,
                'voucher_expires_on' => $search->voucher_expires_on?->toDateString(),
                'voucher_photo_url' => $url($search->voucher_path),
            ] : null,
            'received_at' => $this->created_at->toIso8601String(),
            'closes_at' => $search->closes_at->toIso8601String(),
            'search_status' => $search->status,
            'reservation' => $search->lastReservation()?->only('id', 'status', 'pickup_code'),
            'handled_by' => $this->handler?->name,
            'response' => $response ? [
                'kind' => $response->kind,
                'lines' => $response->lines,
                'total' => $response->total,
                'answer_seconds' => $response->answer_seconds,
                'answered_at' => $response->created_at->toIso8601String(),
            ] : null,
        ];
    }
}
