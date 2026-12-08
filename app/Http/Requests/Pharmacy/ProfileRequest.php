<?php

namespace App\Http\Requests\Pharmacy;

use App\Models\Pharmacy;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Horaires, services et contacts : seuls les champs envoyés sont modifiés. */
class ProfileRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        foreach (['phone', 'mobile'] as $field) {
            if ($this->has($field)) {
                $this->merge([$field => Phone::normalize($this->input($field))]);
            }
        }
        if (is_string($this->input('email'))) {
            $this->merge(['email' => Str::lower(trim($this->input('email')))]);
        }
    }

    public function rules(): array
    {
        $days = implode(',', Pharmacy::DAYS);

        return [
            'hours' => ['sometimes', 'bail', 'required', "array:{$days}", "required_array_keys:{$days}"],
            'hours.*' => ['bail', 'nullable', 'array:open,close', 'required_array_keys:open,close'], // null : fermé
            'hours.*.open' => ['bail', 'string', 'date_format:H:i'],
            'hours.*.close' => ['bail', 'string', 'date_format:H:i', 'after:hours.*.open'],
            'services' => ['sometimes', 'present', 'array', 'list'],
            'services.*' => ['distinct', Rule::in(array_keys(config('rapidpharma.services')))],
            'phone' => ['sometimes', 'bail', 'required', 'string', 'regex:'.Phone::ANY],
            'mobile' => ['sometimes', 'bail', 'nullable', 'string', 'regex:'.Phone::MOBILE],
            'email' => ['sometimes', 'required', 'string', 'email', 'max:190'],
            'address' => ['sometimes', 'nullable', 'string', 'max:200'],
            'landmark' => ['sometimes', 'nullable', 'string', 'max:200'],
            'lat' => ['bail', 'required_with:lng', 'numeric', 'between:4,11'],
            'lng' => ['bail', 'required_with:lat', 'numeric', 'between:-9,-2'],
        ];
    }

    public function messages(): array
    {
        return [
            'hours.required_array_keys' => 'Envoyez les sept jours de la semaine.',
            'hours.*.required_array_keys' => 'Indiquez l\'heure d\'ouverture et de fermeture.',
            'hours.*.open.date_format' => 'Entrez une heure au format HH:MM.',
            'hours.*.close.date_format' => 'Entrez une heure au format HH:MM.',
            'hours.*.close.after' => 'La fermeture doit être après l\'ouverture.',
            'phone.regex' => 'Entrez un numéro ivoirien à 10 chiffres.',
            'mobile.regex' => 'Entrez un numéro mobile ivoirien à 10 chiffres (01, 05 ou 07).',
            'lat.between' => 'La position doit se trouver en Côte d\'Ivoire.',
            'lng.between' => 'La position doit se trouver en Côte d\'Ivoire.',
        ];
    }
}
