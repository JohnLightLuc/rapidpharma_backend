<?php

namespace App\Models;

use App\Models\Concerns\HasPhoto;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CabinetItem extends Model
{
    use HasPhoto;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'expires_on' => 'date',
            'alert_on' => 'date',
            'alerted_at' => 'datetime',
        ];
    }

    /** À rapporter en pharmacie (expired) ou bientôt périmé (soon). */
    public function state(): string
    {
        return match (true) {
            $this->expires_on === null => 'ok',
            $this->expires_on->lt(today()) => 'expired',
            $this->expires_on->lte(today()->addDays(30)) || $this->alert_on?->lte(today()) => 'soon',
            default => 'ok',
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
