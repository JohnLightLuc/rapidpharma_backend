<?php

namespace App\Models;

use App\Models\Concerns\HasPhoto;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Article extends Model
{
    use HasPhoto;

    public const PHOTO = 'cover_path';

    /** Un article signalé reste visible jusqu'à la décision de RapidPharma. */
    public const VISIBLE = ['published', 'reported'];

    /** Canaux de partage suivis (application patient). */
    public const SHARE_CHANNELS = ['whatsapp', 'facebook', 'sms', 'copy', 'other'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
        ];
    }

    /** Articles que les patients peuvent lire. */
    public function scopeVisible(Builder $query): void
    {
        $query->whereIn('status', self::VISIBLE)->whereHas('pharmacy', fn (Builder $pharmacy) => $pharmacy->where('status', 'active'));
    }

    /** Compteur (views, shares, reports), sans changer la date de modification que la relecture compare. */
    public function bump(string $column): void
    {
        self::whereKey($this->id)->toBase()->increment($column);
        $this->setAttribute($column, $this->getAttribute($column) + 1)->syncOriginalAttribute($column);
    }

    /** Temps de lecture en minutes. */
    public function minutes(): int
    {
        return max(1, (int) ceil(count(preg_split('/\s+/u', trim($this->body))) / 200));
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }

    public function writer(): BelongsTo
    {
        return $this->belongsTo(PharmacyUser::class, 'pharmacy_user_id')->withTrashed();
    }

    public function likers(): BelongsToMany
    {
        return $this->belongsToMany(Client::class, 'article_likes');
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }
}
