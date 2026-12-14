<?php

namespace App\Models;

use App\Exceptions\ApiException;
use App\Notifications\NotificationType;
use App\Services\AdminNotifier;
use App\Support\SearchSettings;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\MorphMany;

class Pharmacy extends Model
{
    protected $guarded = ['id'];

    /** Statuts d'une pharmacie dont le dossier a été validé. */
    public const VALIDATED = ['active', 'inactive', 'suspended'];

    /** Clés des horaires : ['lun' => ['open' => '07:30', 'close' => '20:00'], 'dim' => null]. */
    public const DAYS = ['lun', 'mar', 'mer', 'jeu', 'ven', 'sam', 'dim'];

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

    /** Une pharmacie suspendue ou fermée ne remet pas de code et ne répond pas aux requêtes. */
    public function ensureActive(): void
    {
        if ($this->status !== 'active') {
            throw new ApiException(403, 'pharmacy_inactive', "Votre pharmacie n'est pas active. Contactez RapidPharma.", ['status' => $this->status]);
        }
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

    /** Prévient les membres actifs qui ont le droit $right (tous les membres actifs sans droit précisé), sauf $except. */
    /** Une requête de plus sans réponse ; au seuil d'alerte, le back office est prévenu une fois. */
    public static function missedRequests(iterable $ids): void
    {
        $ids = collect($ids)->unique()->values();
        if ($ids->isEmpty()) {
            return;
        }
        static::whereIn('id', $ids)->increment('unanswered_streak'); // RO-25
        $threshold = SearchSettings::get('unanswered_alert_after');
        static::whereIn('id', $ids)->where('status', 'active')->where('unanswered_streak', $threshold)->get(['code', 'name', 'unanswered_streak'])
            ->each(fn (self $p) => AdminNotifier::notify('pharma', "Officine sans réponse · {$p->name}", "{$p->unanswered_streak} requêtes successives sans réponse", ['screen' => 'pharmacies', 'ref' => $p->code]));
    }

    public function informTeam(?string $right, NotificationType $type, string $title, string $body, array $data = [], ?PharmacyUser $except = null): void
    {
        $this->users()->where('active', true)->when($except, fn ($query) => $query->whereKeyNot($except->id))->get()
            ->filter(fn (PharmacyUser $member) => $right === null || $member->hasRight($right))
            ->each(fn (PharmacyUser $member) => $member->inform($type, $title, $body, $data));
    }

    public function tickets(): MorphMany
    {
        return $this->morphMany(Ticket::class, 'requester', 'origin', 'requester_id');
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

    public function currentGarde(): HasOne
    {
        return $this->hasOne(GardeShift::class)->current()->orderByDesc('ends_at');
    }

    /** Horaires dans l'ordre des jours : MySQL ne garde pas l'ordre des clés JSON. */
    public function orderedHours(): ?array
    {
        return $this->hours === null ? null : array_merge(array_fill_keys(self::DAYS, null), $this->hours);
    }

    /**
     * Ouverture à cet instant ; une pharmacie de garde est ouverte jour et nuit.
     *
     * @return array{is_open: ?bool, closes_at: ?string, opens_at: ?string} is_open : null si les horaires ne sont pas renseignés
     */
    public function opening(): array
    {
        if ($this->currentGarde) {
            return ['is_open' => true, 'closes_at' => $this->currentGarde->ends_at->toIso8601String(), 'opens_at' => null];
        }
        if ($this->hours === null) {
            return ['is_open' => null, 'closes_at' => null, 'opens_at' => null];
        }

        $now = CarbonImmutable::now();
        for ($i = 0; $i <= 7; $i++) {
            $day = $now->addDays($i);
            if (! $slot = $this->hours[self::DAYS[$day->dayOfWeekIso - 1]] ?? null) {
                continue;
            }
            $open = $day->setTimeFromTimeString($slot['open']);
            $close = $day->setTimeFromTimeString($slot['close']);
            if ($now->lt($open)) {
                return ['is_open' => false, 'closes_at' => null, 'opens_at' => $open->toIso8601String()];
            }
            if ($now->lt($close)) {
                return ['is_open' => true, 'closes_at' => $close->toIso8601String(), 'opens_at' => null];
            }
        }

        return ['is_open' => false, 'closes_at' => null, 'opens_at' => null];
    }

    public function organismesUpdatedBy(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'organismes_updated_by')->withTrashed();
    }

    /** La liste des prises en charge doit être confirmée une fois par trimestre. */
    public function organismesToConfirm(): bool
    {
        return $this->organismes_confirmed_at === null || $this->organismes_confirmed_at->lt(now()->startOfQuarter());
    }

    public function organismes(): BelongsToMany
    {
        return $this->belongsToMany(Organisme::class)->withTimestamps();
    }
}
