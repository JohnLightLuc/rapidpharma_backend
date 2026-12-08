<?php

namespace App\Support;

use App\Exceptions\ApiException;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;

/** Preuve chiffrée qu'un numéro vient d'être vérifié, en attendant la création du compte. */
class SignupToken
{
    public static function make(string $phone): string
    {
        return Crypt::encrypt(['for' => 'client-signup', 'phone' => $phone, 'exp' => now()->addSeconds(config('rapidpharma.signup_ttl'))->timestamp]);
    }

    /** Retourne le numéro vérifié. */
    public static function phone(string $token): string
    {
        try {
            $data = Crypt::decrypt($token);
        } catch (DecryptException) {
            $data = null;
        }

        if (! is_array($data) || ($data['for'] ?? null) !== 'client-signup' || $data['exp'] < now()->timestamp) {
            throw new ApiException(422, 'signup_expired', 'Votre inscription a expiré. Vérifiez à nouveau votre numéro.');
        }

        return $data['phone'];
    }
}
