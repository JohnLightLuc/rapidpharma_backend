<?php

namespace App\Http\Requests\Client;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;

class PhoneRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        $this->merge(['phone' => Phone::normalize($this->input('phone'))]);
    }

    public function rules(): array
    {
        return ['phone' => ['bail', 'required', 'string', 'regex:'.Phone::MOBILE]];
    }

    public function messages(): array
    {
        return ['phone.regex' => 'Entrez un numéro mobile ivoirien à 10 chiffres (01, 05 ou 07).'];
    }
}
