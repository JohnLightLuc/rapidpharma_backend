<?php

namespace App\Models;

use App\Http\Resources\PharmacyUserResource;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Laravel\Sanctum\HasApiTokens;

/** Membre d'équipe d'une pharmacie. Même compte sur le web et sur l'application mobile. */
class PharmacyUser extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'rights' => 'array',
            'active' => 'boolean',
            'last_login_at' => 'datetime',
        ];
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }

    public function pushDevices(): MorphMany
    {
        return $this->morphMany(PushDevice::class, 'owner');
    }

    /** Ouvre l'accès sur un appareil (web ou mobile) ; même contenu après une connexion et une inscription. */
    public function login(string $device): array
    {
        $this->update(['last_login_at' => now(), 'last_device' => $device]);
        $this->log('Connexion', $device);

        return ['token' => $this->createToken($device)->plainTextToken, 'member' => new PharmacyUserResource($this)];
    }

    /** Journal d'activité de la pharmacie ; $device : web ou mobile. */
    public function log(string $action, string $device, ?string $target = null): void
    {
        PharmacyActivity::create(['pharmacy_id' => $this->pharmacy_id, 'pharmacy_user_id' => $this->id, 'action' => $action, 'target' => $target, 'device' => $device]);
    }

    public function isTitulaire(): bool
    {
        return $this->role === 'titulaire';
    }

    /** Le titulaire a tous les droits ; un assistant, ceux qui lui sont attribués. */
    public function hasRight(string $right): bool
    {
        return $this->isTitulaire() || in_array($right, $this->rights ?? [], true);
    }
}
