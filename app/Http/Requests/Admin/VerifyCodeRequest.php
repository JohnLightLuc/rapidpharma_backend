<?php

namespace App\Http\Requests\Admin;

class VerifyCodeRequest extends EmailRequest
{
    public function rules(): array
    {
        return parent::rules() + ['code' => ['bail', 'required', 'string', 'digits:6']];
    }
}
