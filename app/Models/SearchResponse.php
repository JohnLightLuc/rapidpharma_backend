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

    /** @return list<array{n: string, q: int, unit_price: int}> produits disponibles */
    public function items(): array
    {
        return array_values(array_map(fn (array $line) => ['n' => $line['n'], 'q' => $line['q'], 'unit_price' => $line['unit_price']], array_filter($this->lines, fn (array $line) => $line['available'])));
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
