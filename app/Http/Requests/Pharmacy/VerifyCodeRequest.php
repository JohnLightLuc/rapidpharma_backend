<?php

namespace App\Http\Requests\Pharmacy;

class VerifyCodeRequest extends LoginRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'code' => ['bail', 'required', 'string', 'digits:6'],
            'device' => ['nullable', 'in:web,mobile'],
        ];
    }
}
