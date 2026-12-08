<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Pharmacy extends Model
{
    protected $guarded = ['id'];

    /** Statuts d'une pharmacie dont le dossier a été validé. */
    public const VALIDATED = ['active', 'inactive', 'suspended'];

    protected function casts(): array
    {
        return [
            'hours' => 'array',
            'services' => 'array',
            'available' => 'boolean',
            'validated_at' => 'datetime',
            'terms_accepted_at' => 'datetime',
            'organismes_confirmed_at' => 'datetime',
            'organismes_updated_at' => 'datetime',
        ];
    }

    public function documents(): HasMany
    {
        return $this->hasMany(PharmacyDocument::class);
    }

    public function titulaireAccount(): HasOne
    {
        return $this->hasOne(PharmacyUser::class)->where('role', 'titulaire');
    }

    public function users(): HasMany
    {
        return $this->hasMany(PharmacyUser::class);
    }

    public function box(): HasOne
    {
        return $this->hasOne(CollectionBox::class);
    }

    public function searchCodes(): HasMany
    {
        return $this->hasMany(SearchCode::class);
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

    public function reviews(): HasMany
    {
        return $this->hasMany(Review::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function articles(): HasMany
    {
        return $this->hasMany(Article::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(PharmacyActivity::class);
    }

    public function gardeShifts(): HasMany
    {
        return $this->hasMany(GardeShift::class);
    }

    public function organismes(): BelongsToMany
    {
        return $this->belongsToMany(Organisme::class)->withTimestamps();
    }
}
