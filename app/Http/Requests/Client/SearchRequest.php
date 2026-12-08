<?php

namespace App\Http\Requests\Client;

use App\Models\Organisme;
use App\Support\Photo;
use App\Support\SearchSettings;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class SearchRequest extends FormRequest
{
    protected function prepareForValidation(): void
    {
        if (is_array($this->input('products'))) {
            $this->merge(['products' => array_map(fn ($product) => is_array($product) && is_string($product['n'] ?? null) ? ['n' => Str::squish($product['n'])] + $product : $product, $this->input('products'))]);
        }
    }

    public function rules(): array
    {
        return [
            'code' => ['required', 'string', 'max:10'],
            'mode' => ['required', 'in:ordonnance,photo,liste'],
            'products' => ['exclude_unless:mode,liste', 'required', 'array', 'list', 'max:20'],
            'products.*' => ['array:n,q'],
            'products.*.n' => ['exclude_unless:mode,liste', 'required', 'string', 'max:120', 'distinct:ignore_case'],
            'products.*.q' => ['exclude_unless:mode,liste', 'nullable', 'integer', 'between:1,99'],
            'photo' => ['exclude_if:mode,liste', 'bail', 'required', ...Photo::RULES],
            'lat' => ['required', 'numeric', 'between:4,11'],
            'lng' => ['required', 'numeric', 'between:-9,-2'],
            'zone_label' => ['nullable', 'string', 'max:120'],
            'radius_km' => ['nullable', 'numeric', 'min:0.5', 'max:'.SearchSettings::get('radius_max')],
            'coverage' => ['nullable', 'in:assurance,bon'],
            'organisme_id' => ['exclude_without:coverage', 'required', 'integer', Rule::exists('organismes', 'id')->whereIn('status', Organisme::LISTED)],
            'voucher_number' => ['exclude_unless:coverage,bon', 'required', 'string', 'max:60'],
            'voucher_expires_on' => ['exclude_unless:coverage,bon', 'nullable', 'date_format:Y-m-d', 'after_or_equal:today'],
            'voucher_photo' => ['exclude_unless:coverage,bon', 'bail', 'nullable', ...Photo::RULES],
        ];
    }

    public function messages(): array
    {
        return [
            'lat.between' => 'La position doit se trouver en Côte d\'Ivoire.',
            'lng.between' => 'La position doit se trouver en Côte d\'Ivoire.',
            'photo.required' => 'Ajoutez une photo lisible.',
            'products.required' => 'Ajoutez au moins un produit.',
            'voucher_expires_on.after_or_equal' => 'Ce bon n\'est plus valable.',
        ];
    }

    /** Colonnes de `searches`, sans les photos. */
    public function searchData(): array
    {
        $data = $this->validated();

        return Arr::only($data, ['mode', 'lat', 'lng', 'zone_label', 'organisme_id', 'voucher_number', 'voucher_expires_on']) + [
            'products' => isset($data['products']) ? array_map(fn (array $product) => ['n' => $product['n'], 'q' => (int) ($product['q'] ?? 1)], $data['products']) : null,
            'radius_km' => $data['radius_km'] ?? SearchSettings::get('radius_default'),
            'with_coverage' => isset($data['coverage']),
            'coverage_kind' => $data['coverage'] ?? null,
        ];
    }

    public function photos(): array
    {
        return array_filter(['media_path' => $this->validated('photo'), 'voucher_path' => $this->validated('voucher_photo')]);
    }
}
