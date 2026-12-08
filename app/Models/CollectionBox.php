<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollectionBox extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'installed_at' => 'datetime',
            'last_collected_at' => 'datetime',
        ];
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }

    public function deposits(): HasMany
    {
        return $this->hasMany(BoxDeposit::class);
    }

    public function collections(): HasMany
    {
        return $this->hasMany(BoxCollection::class);
    }
}
