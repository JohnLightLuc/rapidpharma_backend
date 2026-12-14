<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Appointment extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'scheduled_at' => 'datetime',
            'remind_at' => 'datetime',
            'reminded_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'attended' => 'boolean',
        ];
    }

    /** Rappels proposés, en heures avant le rendez-vous. */
    public const REMINDERS = ['1h' => 1, '3h' => 3, '1d' => 24, '2d' => 48, '1w' => 168];

    public function state(): string
    {
        return match (true) {
            $this->cancelled_at !== null => 'cancelled',
            $this->scheduled_at->isPast() => 'past',
            default => 'upcoming',
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
