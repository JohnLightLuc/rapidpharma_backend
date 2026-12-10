<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WalletTransaction extends Model
{
    protected $guarded = ['id'];

    public function label(): string
    {
        return match ($this->type) {
            'recharge' => 'Recharge',
            'search' => 'Recherche de disponibilité',
            'subscription' => 'Abonnement',
            'reservation_fee' => 'Frais de réservation',
            'recredit' => match (strtok((string) $this->reference, '-')) {
                'RQ' => 'Recrédit · recherche sans réponse',
                'PAY' => 'Recrédit · réservation',
                default => 'Recrédit',
            },
        };
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    /** Administrateur à l'origine d'un mouvement manuel. */
    public function admin(): BelongsTo
    {
        return $this->belongsTo(Admin::class);
    }
}
