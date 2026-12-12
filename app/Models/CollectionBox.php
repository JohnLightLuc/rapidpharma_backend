<?php

namespace App\Models;

use App\Models\Concerns\HasPhoto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class CollectionBox extends Model
{
    use HasPhoto;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'installed_at' => 'datetime',
            'last_collected_at' => 'datetime',
        ];
    }

    public function fillPercent(): int
    {
        return (int) min(100, round($this->fill / max(1, $this->capacity) * 100));
    }

    /** À vider : seuil de la RG-85 atteint. */
    public function needsEmptying(): bool
    {
        return $this->fillPercent() >= config('rapidpharma.box.alert');
    }

    /** Plus proposée aux patients (un patient déjà devant peut encore déposer). */
    public function isFull(): bool
    {
        return $this->fill >= $this->capacity;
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
