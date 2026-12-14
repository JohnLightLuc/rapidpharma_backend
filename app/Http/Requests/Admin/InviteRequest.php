<?php

namespace App\Http\Requests\Admin;

use Illuminate\Validation\Rule;

class InviteRequest extends EmailRequest
{
    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'email' => [...parent::rules()['email'], Rule::unique('admins', 'email')],
            'phone' => ['nullable', 'string', 'max:20'],
            'role' => ['required', Rule::in(array_keys(config('roles')))],
            'message' => ['nullable', 'string', 'max:500'], // ajouté à l'e-mail, jamais enregistré
        ];
    }
}
