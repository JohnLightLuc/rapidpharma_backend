<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Subscription extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'starts_at' => 'date',
            'ends_at' => 'date',
        ];
    }

    /** Calculé sur les dates : exact même avant le passage de la tâche quotidienne. */
    public function state(): string
    {
        return match (true) {
            $this->status === 'cancelled' => 'cancelled',
            $this->ends_at->lt(today()) => 'expired',
            $this->starts_at->gt(today()) => 'upcoming',
            default => 'active',
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }
}
