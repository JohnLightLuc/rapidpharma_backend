<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SearchResponse extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'lines' => 'array',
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

    public function author(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'pharmacy_user_id')->withTrashed();
    }
}
