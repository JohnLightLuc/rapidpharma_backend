<?php

namespace App\Http\Requests\Pharmacy;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

class AnswerRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_array($this->input('lines'))) {
            $this->merge(['lines' => array_map(fn ($line) => is_array($line) && is_string($line['n'] ?? null) ? ['n' => Str::squish($line['n'])] + $line : $line, $this->input('lines'))]);
        }
    }

    public function rules(): array
    {
        return [
            'lines' => ['present', 'array', 'list', 'max:30'], // vide : rien n'est disponible
            'lines.*' => ['array:n,q,available,unit_price,equivalent'],
            'lines.*.n' => ['required', 'string', 'max:120', 'distinct:ignore_case'],
            'lines.*.q' => ['required', 'integer', 'between:1,99'],
            'lines.*.available' => ['required', 'boolean'],
            'lines.*.unit_price' => ['required_if_accepted:lines.*.available', 'nullable', 'integer', 'between:1,5000000'],
            'lines.*.equivalent' => ['nullable', 'string', 'max:120'],
        ];
    }

    public function messages(): array
    {
        return ['lines.*.unit_price.required_if_accepted' => 'Indiquez le prix unitaire de chaque produit disponible.'];
    }

    /** Un produit disponible a un prix ; un produit indisponible peut avoir un équivalent. */
    public function lines(): array
    {
        return array_map(function (array $line) {
            $available = (bool) $line['available'];

            return [
                'n' => $line['n'],
                'q' => (int) $line['q'],
                'available' => $available,
                'unit_price' => $available ? (int) $line['unit_price'] : null,
                'equivalent' => $available ? null : ($line['equivalent'] ?? null),
            ];
        }, $this->validated('lines'));
    }
}
