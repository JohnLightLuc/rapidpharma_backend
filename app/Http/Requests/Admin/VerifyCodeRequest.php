<?php

namespace App\Http\Requests\Admin;

class VerifyCodeRequest extends EmailRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'code' => ['bail', 'required', 'string', 'digits:6'],
            // Le back office appelle l'API depuis son serveur : il transmet l'appareil de l'administrateur, montré dans ses sessions.
            'client_ip' => ['nullable', 'ip'],
            'client_agent' => ['nullable', 'string', 'max:255'],
        ];
    }
}
