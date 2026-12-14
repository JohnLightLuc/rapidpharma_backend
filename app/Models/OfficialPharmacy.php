<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Officine de la liste officielle (autorisations d'ouverture), importée par le back office pour le rapprochement KYC. */
class OfficialPharmacy extends Model
{
    protected $guarded = ['id'];
}
