<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SearchDispatch extends Model
{
    public const OPEN = ['new', 'seen'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'seen_at' => 'datetime',
            'distance_km' => 'float',
        ];
    }

    /** Requête ni traitée ni expirée. */
    public function scopeOpen(Builder $query): void
    {
        $query->whereIn('state', self::OPEN);
    }

    public function search(): BelongsTo
    {
        return $this->belongsTo(Search::class);
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }

    public function handler(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'handled_by')->withTrashed();
    }
}
