<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Période de garde d'une pharmacie. */
class GardeShift extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
        ];
    }

    /** Garde en cours, d'un planning publié (RG-101). */
    public function scopeCurrent(Builder $query): void
    {
        $query->where('starts_at', '<=', now())->where('ends_at', '>', now())->whereRelation('planning', 'status', 'published');
    }

    public function planning(): BelongsTo
    {
        return $this->belongsTo(GardePlanning::class, 'garde_planning_id');
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }
}
