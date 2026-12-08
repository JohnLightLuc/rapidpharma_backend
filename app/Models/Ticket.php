<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class Ticket extends Model
{
    public const CATEGORIES = ['recredit', 'signalement', 'paiement', 'technique', 'box', 'autre'];

    public const STATUSES = ['new' => 'Nouveau', 'in_progress' => 'En cours', 'waiting' => 'En attente du demandeur', 'solved' => 'Résolu', 'closed' => 'Clôturé'];

    public const PRIORITIES = ['haute', 'normale', 'basse'];

    public const CLOSE_REASONS = ['Résolu', 'Recrédit effectué', 'Sans suite', 'Doublon'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'first_response_at' => 'datetime',
            'closed_at' => 'datetime',
        ];
    }

    /** Patient ou pharmacie, selon `origin`. */
    public function requester(): MorphTo
    {
        return $this->morphTo(__FUNCTION__, 'origin', 'requester_id');
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(Admin::class, 'assigned_to');
    }

    public function messages(): HasMany
    {
        return $this->hasMany(TicketMessage::class);
    }
}
