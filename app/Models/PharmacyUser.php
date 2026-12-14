<?php

namespace App\Models;

use App\Http\Resources\PharmacyUserResource;
use App\Models\Concerns\Informable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;

/** Membre d'équipe d'une pharmacie. Même compte sur le web et sur l'application mobile. */
class PharmacyUser extends Authenticatable
{
    use HasApiTokens, Informable, Notifiable, SoftDeletes;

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

    /** Ouvre l'accès sur un appareil (web ou mobile) ; même contenu après une connexion et une inscription. */
    public function login(string $device): array
    {
        $this->update(['last_login_at' => now(), 'last_device' => $device]);
        $this->log('Connexion', $device);

        return ['token' => $this->createToken($device)->plainTextToken, 'member' => new PharmacyUserResource($this)];
    }

    /** Journal d'activité de la pharmacie ; $device : web ou mobile, par défaut l'appareil connecté. */
    public function log(string $action, ?string $device = null, ?string $target = null, ?string $details = null): void
    {
        $device ??= $this->currentAccessToken()->name ?? 'mobile';
        PharmacyActivity::create([
            'pharmacy_id' => $this->pharmacy_id,
            'pharmacy_user_id' => $this->id,
            'action' => $action,
            'category' => PharmacyActivity::categoryOf($action),
            'target' => $target,
            'details' => $details === null ? null : Str::limit($details, 250),
            'device' => $device,
        ]);
    }

    /** Ferme les connexions ouvertes et annule les codes déjà envoyés. */
    public function revokeAccess(): void
    {
        $this->tokens()->delete();
        PharmacyUserOtp::where('pharmacy_user_id', $this->id)->whereNull('consumed_at')->update(['consumed_at' => now()]);
    }

    public function isTitulaire(): bool
    {
        return $this->role === 'titulaire';
    }

    /** Droits effectifs, dans l'ordre de config/rights.php. */
    public function grantedRights(): array
    {
        return array_values(array_filter(array_keys(config('rights')), $this->hasRight(...)));
    }

    /** Le titulaire a tous les droits ; un assistant, ceux qui lui sont attribués. */
    public function hasRight(string $right): bool
    {
        return $this->isTitulaire() || in_array($right, $this->rights ?? [], true);
    }
}
