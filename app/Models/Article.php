<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Article extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'published_at' => 'datetime',
        ];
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
