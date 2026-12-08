<?php

namespace App\Http\Requests\Pharmacy;

/** Inscription complète : les trois étapes sont envoyées ensemble. */
class SignupRequest extends ApplicationRequest
{
    public function rules(): array
    {
        return $this->fields() + $this->commune() + $this->documents() + [
            'signup_token' => ['required', 'string'],
            'terms' => ['accepted'],
            'device' => ['nullable', 'in:web,mobile'],
        ];
    }
}
