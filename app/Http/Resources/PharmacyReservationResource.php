<?php

namespace App\Http\Resources;

use App\Models\Reservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Mise de côté vue par la pharmacie. Du patient, seul le numéro masqué est transmis.
 *
 * @mixin Reservation
 */
class PharmacyReservationResource extends JsonResource
{
    public const WITH = ['search.code', 'search.organisme', 'search.dispatches', 'response', 'client', 'payment', 'agent', 'review'];

    public function toArray(Request $request): array
    {
        $search = $this->search;
        $dispatch = $search->dispatches->firstWhere('pharmacy_id', $this->pharmacy_id);

        return [
            'id' => $this->id,
            'status' => $this->status,
            'pickup_code' => $this->pickup_code,
            'patient' => $this->client->maskedPhone(),
            'items' => $this->items(),
            'total_counter' => $this->total_counter, // à encaisser en entier : le frais n'est pas un acompte
            'fee' => $this->fee,
            'fee_pharmacy' => $this->payment?->status === 'refunded' ? 0 : $this->fee_pharmacy,
            'refunded' => $this->payment?->status === 'refunded',
            'created_at' => $this->created_at->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'refused_at' => $this->refused_at?->toIso8601String(),
            'refusal_reason' => $this->refusal_reason,
            'pickup' => $this->status === 'picked' ? ['at' => $this->picked_at->toIso8601String(), 'agent' => $this->agent?->name, 'payment' => $this->counter_payment] : null,
            'request' => [
                'id' => $dispatch?->id,
                'code' => $search->code->code,
                'mode' => $search->mode,
                'received_at' => $dispatch?->created_at->toIso8601String(),
                'distance_km' => $dispatch?->distance_km,
                'coverage' => $search->with_coverage ? ['kind' => $search->coverage_kind, 'organisme' => $search->organisme?->name, 'voucher_number' => $search->voucher_number] : null,
            ],
            'review' => $this->review ? new ReviewResource($this->review) : null,
        ];
    }
}
