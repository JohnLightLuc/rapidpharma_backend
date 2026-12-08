<?php

namespace App\Models;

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
