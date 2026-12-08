<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SearchDispatch extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'seen_at' => 'datetime',
            'distance_km' => 'float',
        ];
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
