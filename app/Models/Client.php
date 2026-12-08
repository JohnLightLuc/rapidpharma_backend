<?php

namespace App\Models;

use App\Exceptions\ApiException;
use App\Support\Plans;
use App\Support\SearchSettings;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Str;
use Laravel\Sanctum\HasApiTokens;
use RuntimeException;

/** Patient. Son téléphone est son identifiant de connexion. */
class Client extends Authenticatable
{
    use HasApiTokens, Notifiable;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'birth_date' => 'date',
            'notify_searches' => 'boolean',
            'notify_health' => 'boolean',
            'notify_subscription' => 'boolean',
            'terms_accepted_at' => 'datetime',
            'last_login_at' => 'datetime',
            'anonymized_at' => 'datetime',
        ];
    }

    /** Crée le compte d'un numéro vérifié ; null si ce numéro a déjà un compte. */
    public static function register(string $phone, array $profile): ?self
    {
        for ($try = 0; $try < 10; $try++) {
            if (static::where('phone', $phone)->exists()) {
                return null;
            }
            try {
                // RP-48213 ; un chiffre de plus si les tirages tombent sur des identifiants déjà pris.
                $digits = 5 + intdiv($try, 3);

                return static::create([
                    ...$profile,
                    'phone' => $phone,
                    'public_id' => 'RP-'.random_int(10 ** ($digits - 1), 10 ** $digits - 1),
                    'terms_accepted_at' => now(), // acceptées sur l'écran « Votre numéro de téléphone »
                ])->refresh();
            } catch (UniqueConstraintViolationException) {
                // identifiant déjà pris, ou compte créé au même instant : on revérifie
            }
        }

        throw new RuntimeException('Aucun identifiant patient libre.');
    }

    public function ensureActive(): void
    {
        if ($this->status !== 'active') {
            throw new ApiException(403, 'account_suspended', 'Votre compte est suspendu. Contactez le support RapidPharma.');
        }
    }

    /** Gratuit avec un abonnement actif (RG-42). */
    public function searchCost(): int
    {
        return $this->activeSubscription() ? 0 : SearchSettings::price();
    }

    /** Seule partie du numéro montrée aux pharmacies. */
    public function maskedPhone(): string
    {
        return Str::substr($this->phone, 0, 2).' •• •• •• '.Str::substr($this->phone, -2);
    }

    /** Patients dont un abonnement en cours comprend ce service (config/rapidpharma.php, plans). */
    public function scopeWithService(Builder $query, string $service): void
    {
        $plans = array_keys(array_filter(Plans::all(), fn (array $plan) => in_array($service, $plan['services'], true)));
        $query->whereHas('subscriptions', fn (Builder $subscriptions) => $subscriptions->where('status', 'active')->whereIn('plan', $plans)->whereDate('starts_at', '<=', now())->whereDate('ends_at', '>=', now()));
    }

    /** Patients à prévenir pour ce service de l'espace santé. */
    public function scopeRemindable(Builder $query, string $service): void
    {
        $query->where('status', 'active')->whereNull('anonymized_at')->where('notify_health', true)->withService($service);
    }

    /** Notification affichée dans l'application. $id : pour ne jamais envoyer deux fois la même. */
    public function inform(string $type, string $title, string $body, array $data = [], ?string $id = null): void
    {
        $id ??= (string) Str::uuid();
        if ($this->notifications()->whereKey($id)->exists()) {
            return;
        }
        $this->notifications()->create(['id' => $id, 'type' => $type, 'data' => compact('title', 'body') + $data]);
    }

    public function addresses(): HasMany
    {
        return $this->hasMany(ClientAddress::class);
    }

    public function organismes(): BelongsToMany
    {
        return $this->belongsToMany(Organisme::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(WalletTransaction::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function searches(): HasMany
    {
        return $this->hasMany(Search::class);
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

    public function boxDeposits(): HasMany
    {
        return $this->hasMany(BoxDeposit::class);
    }

    public function likedArticles(): BelongsToMany
    {
        return $this->belongsToMany(Article::class, 'article_likes');
    }

    public function medications(): HasMany
    {
        return $this->hasMany(Medication::class);
    }

    public function appointments(): HasMany
    {
        return $this->hasMany(Appointment::class);
    }

    public function cabinetItems(): HasMany
    {
        return $this->hasMany(CabinetItem::class);
    }

    public function dataExports(): HasMany
    {
        return $this->hasMany(ClientDataExport::class);
    }

    public function pushDevices(): MorphMany
    {
        return $this->morphMany(PushDevice::class, 'owner');
    }

    /** Abonnement en cours ; un renouvellement payé d'avance ne compte qu'à partir de son début. */
    public function activeSubscription(): ?Subscription
    {
        return $this->subscriptions()->where('status', 'active')->whereDate('starts_at', '<=', now())->whereDate('ends_at', '>=', now())->latest('ends_at')->first();
    }
}
