<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Formule d'abonnement. `key` est gardé dans les abonnements et les paiements : il ne change jamais. */
class Plan extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['services' => 'array', 'active' => 'boolean', 'price' => 'integer', 'months' => 'integer', 'position' => 'integer'];
    }
}
