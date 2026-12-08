<?php

namespace App\Http\Resources;

use App\Models\Reservation;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Réservation vue par le patient.
 *
 * @mixin Reservation
 */
class ReservationResource extends JsonResource
{
    public const WITH = ['search', 'response', 'pharmacy', 'payment', 'agent', 'review'];

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'pickup_code' => $this->pickup_code,
            'qr' => 'RAPIDPHARMA-RETRAIT-'.str_replace(' ', '', $this->pickup_code),
            'search' => $this->search->ref,
            'pharmacy' => [
                ...$this->pharmacy->only('code', 'name', 'commune', 'quartier', 'address', 'landmark', 'phone'),
                'lat' => (float) $this->pharmacy->lat,
                'lng' => (float) $this->pharmacy->lng,
            ],
            'items' => $this->items(),
            'total_counter' => $this->total_counter,
            'fee' => $this->fee,
            'fee_pharmacy' => $this->fee_pharmacy,
            'fee_platform' => $this->fee_platform,
            'refunded' => $this->payment?->status === 'refunded',
            'paid_at' => $this->paid_at->toIso8601String(),
            'expires_at' => $this->expires_at->toIso8601String(),
            'confirmed_at' => $this->confirmed_at?->toIso8601String(),
            'refused_at' => $this->refused_at?->toIso8601String(),
            'refusal_reason' => $this->refusal_reason,
            'pickup' => $this->status === 'picked' ? [
                'at' => $this->picked_at->toIso8601String(),
                'agent' => $this->agent?->name,
                'role' => $this->agent?->role,
                'payment' => $this->counter_payment,
                'prescription_checked' => $this->prescription_checked,
            ] : null,
            'review' => $this->review ? new ReviewResource($this->review) : null,
        ];
    }
}
