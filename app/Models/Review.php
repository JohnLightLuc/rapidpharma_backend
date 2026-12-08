<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Review extends Model
{
    /** Points proposés : les cinq premiers pour une bonne note, les autres pour une note de 3 ou moins. */
    public const TAGS = ['Réponse rapide', 'Produits disponibles', 'Accueil agréable', 'Appli simple', 'Bon conseil', 'Trop lent', 'Infos inexactes', 'Produit absent au comptoir', 'Accueil', 'Appli compliquée'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'tags' => 'array',
            'rating' => 'integer',
        ];
    }

    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }

    public function search(): BelongsTo
    {
        return $this->belongsTo(Search::class);
    }

    public function reservation(): BelongsTo
    {
        return $this->belongsTo(Reservation::class);
    }

    public function pharmacy(): BelongsTo
    {
        return $this->belongsTo(Pharmacy::class);
    }
}
