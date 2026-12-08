<?php

namespace App\Support;

/** Numéros ivoiriens, toujours enregistrés sur 10 chiffres sans indicatif : 0708123456. */
class Phone
{
    /** Mobiles uniquement (01, 05, 07) : un fixe ne reçoit pas de SMS. */
    public const MOBILE = '/^0[157]\d{8}$/D';

    /** Mobiles et fixes. */
    public const ANY = '/^(?:0[157]|2[157])\d{8}$/D';

    public static function normalize(mixed $value): mixed
    {
        if (! is_string($value)) {
            return $value; // laissé tel quel, la validation le refusera
        }

        return preg_replace('/^(?:\+|00)?225(?=\d{10}$)/D', '', preg_replace('/[\s().\-]+/', '', $value) ?? $value);
    }
}
