<?php

namespace App\Http\Requests\Client;

use Illuminate\Foundation\Http\FormRequest;

/** Seuls les champs envoyés sont modifiés. */
class ProfileRequest extends FormRequest
{
    public static function profile(): array
    {
        return [
            'nom' => ['required', 'string', 'max:80'],
            'prenoms' => ['required', 'string', 'max:120'],
            'email' => ['nullable', 'string', 'email', 'max:190'],
            'birth_date' => ['nullable', 'date_format:Y-m-d', 'before_or_equal:today', 'after:1900-01-01'],
            'blood_group' => ['nullable', 'in:A+,A-,B+,B-,AB+,AB-,O+,O-'],
        ];
    }

    public function rules(): array
    {
        $rules = self::profile() + [
            'notify_searches' => ['required', 'boolean'],
            'notify_health' => ['required', 'boolean'],
            'notify_subscription' => ['required', 'boolean'],
        ];

        return array_map(fn (array $rule) => ['sometimes', ...$rule], $rules);
    }
}
