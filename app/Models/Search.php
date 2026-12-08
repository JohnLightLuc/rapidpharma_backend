<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Search extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'products' => 'array',
            'with_coverage' => 'boolean',
            'lat' => 'float',
            'lng' => 'float',
            'radius_km' => 'float',
            'voucher_expires_on' => 'date',
            'closes_at' => 'datetime',
            'ended_at' => 'datetime',
            'products_found' => 'boolean',
            'media_purged_at' => 'datetime',
        ];
    }

    /** Les pharmacies peuvent encore répondre. */
    public function isRunning(): bool
    {
        return $this->ended_at === null && $this->closes_at->isFuture();
    }

    public function scopeRunning(Builder $query): void
    {
        $query->whereNull('ended_at')->where('closes_at', '>', now());
    }

    /** Sans réponse, la même demande peut repartir tant que le code est valable ; une seule fois par recherche. */
    public function canRelaunch(): bool
    {
        return in_array($this->status, ['no_answer', 'recredited'], true) && $this->media_purged_at === null && $this->code->isUsable();
    }

    /** Les réponses restent réservables jusqu'à la fin du code, même après le délai de réponse. */
    public function canReserve(): bool
    {
        return $this->status === 'answered' && $this->code->expires_at->isFuture();
    }

    /** Dernière réservation : la seule qui puisse être active. */
    public function lastReservation(): ?Reservation
    {
        return $this->reservations->sortByDesc('id')->first();
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function code(): BelongsTo
    {
        return $this->belongsTo(SearchCode::class, 'search_code_id');
    }

    public function organisme(): BelongsTo
    {
        return $this->belongsTo(Organisme::class);
    }

    public function dispatches(): HasMany
    {
        return $this->hasMany(SearchDispatch::class);
    }

    public function responses(): HasMany
    {
        return $this->hasMany(SearchResponse::class);
    }

    public function reservations(): HasMany
    {
        return $this->hasMany(Reservation::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }
}
