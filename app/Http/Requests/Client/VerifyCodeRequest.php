<?php

namespace App\Http\Requests\Client;

class VerifyCodeRequest extends PhoneRequest
{
    public function rules(): array
    {
        return parent::rules() + [
            'code' => ['bail', 'required', 'string', 'digits:6'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ];
    }
}
