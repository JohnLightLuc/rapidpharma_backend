<?php

namespace App\Http\Requests\Pharmacy;

use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Ajout (POST) ou modification (PATCH) d'un membre de l'équipe. */
class MemberRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if ($this->has('phone')) {
            $this->merge(['phone' => Phone::normalize($this->input('phone'))]);
        }
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        $free = fn (string $column) => Rule::unique('pharmacy_users', $column)->ignore($this->route('member'));
        $rules = [
            'name' => ['required', 'string', 'max:120'],
            'phone' => ['bail', 'required', 'string', 'regex:'.Phone::MOBILE, $free('phone')],
            'email' => ['bail', 'nullable', 'string', 'email', 'max:190', $free('email')],
            'rights' => ['present', 'array', 'list'],
        ];
        $rules['job_title'] = ['nullable', 'string', 'max:60'];
        if ($this->isMethod('PATCH')) {
            $rules = array_map(fn (array $rule) => ['sometimes', ...$rule], $rules) + ['active' => ['sometimes', 'required', 'boolean']];
        }

        return $rules + ['rights.*' => ['distinct', Rule::in(array_keys(config('rights')))]];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Entrez un numéro mobile ivoirien à 10 chiffres (01, 05 ou 07).',
            'phone.unique' => 'Ce numéro est déjà rattaché à une pharmacie.',
            'email.unique' => 'Cet e-mail est déjà rattaché à une pharmacie.',
        ];
    }
}
