<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Reservation extends Model
{
    public const ACTIVE = ['to_confirm', 'to_pickup'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'paid_at' => 'datetime',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'refused_at' => 'datetime',
            'picked_at' => 'datetime',
            'prescription_checked' => 'boolean',
        ];
    }

    public function isActive(): bool
    {
        return in_array($this->status, self::ACTIVE, true);
    }

    /** Produits mis de côté : ceux que la pharmacie a déclarés disponibles. */
    public function items(): array
    {
        return $this->response->items();
    }

    public function search(): BelongsTo
    {
        return $this->belongsTo(Search::class);
    }

    public function response(): BelongsTo
    {
        return $this->belongsTo(SearchResponse::class, 'search_response_id');
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function agent(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'picked_by')->withTrashed();
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }
}
