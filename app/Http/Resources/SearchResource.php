<?php

namespace App\Http\Resources;

use App\Models\Search;
use App\Models\SearchResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Arr;

/**
 * Recherche vue par le patient ; les réponses ne sont jointes que dans le détail.
 *
 * @mixin Search
 */
class SearchResource extends JsonResource
{
    private const ORDER = ['all' => 0, 'partial' => 1, 'none' => 2];

    public function toArray(Request $request): array
    {
        return [
            'ref' => $this->ref,
            'status' => $this->status,
            'code' => $this->code->code,
            'code_expires_at' => $this->code->expires_at->toIso8601String(),
            'issued_by' => $this->code->pharmacy->name,
            'mode' => $this->mode,
            'products' => $this->products ?? [],
            'zone' => $this->zone_label,
            'radius_km' => $this->radius_km,
            'coverage' => $this->with_coverage ? ['kind' => $this->coverage_kind, 'organisme' => $this->organisme?->name, 'voucher_number' => $this->voucher_number] : null,
            'cost' => $this->cost,
            'created_at' => $this->created_at->toIso8601String(),
            'closes_at' => $this->closes_at->toIso8601String(),
            'ended_at' => $this->ended_at?->toIso8601String(),
            'stop_reason' => $this->stop_reason,
            'products_found' => $this->products_found,
            'can_relaunch' => $this->canRelaunch(),
            'can_reserve' => $this->canReserve(),
            'reservation' => ($reservation = $this->resource->lastReservation()) ? [
                ...$reservation->only('id', 'status', 'pickup_code'),
                'pharmacy' => $reservation->pharmacy->name,
                'expires_at' => $reservation->expires_at->toIso8601String(),
            ] : null,
            'review' => $this->review ? new ReviewResource($this->review) : null,
            'pharmacies_count' => $this->dispatches_count,
            'responses_count' => $this->responses_count,
            'responses' => $this->when($this->resource->relationLoaded('responses'), fn () => $this->answers()),
        ];
    }

    /** Par disponibilité, puis par distance. Les prix ne servent qu'à la réservation : ils ne sont pas montrés ici. */
    private function answers(): array
    {
        $distances = $this->dispatches->pluck('distance_km', 'pharmacy_id');

        $tried = $this->reservations->pluck('search_response_id');

        return $this->responses
            ->sortBy(fn (SearchResponse $response) => [self::ORDER[$response->kind], $distances[$response->pharmacy_id]])
            ->map(fn (SearchResponse $response) => [
                'id' => $response->id,
                'kind' => $response->kind,
                'can_reserve' => $this->canReserve() && $response->kind !== 'none' && ! $tried->contains($response->id),
                'lines' => array_map(fn (array $line) => Arr::only($line, ['n', 'q', 'available', 'equivalent']), $response->lines),
                'distance_km' => $distances[$response->pharmacy_id],
                'answered_at' => $response->created_at->toIso8601String(),
                'pharmacy' => [
                    ...$response->pharmacy->only('code', 'name', 'commune', 'quartier', 'address', 'landmark', 'phone'),
                    'lat' => (float) $response->pharmacy->lat,
                    'lng' => (float) $response->pharmacy->lng,
                ],
            ])->values()->all();
    }
}
