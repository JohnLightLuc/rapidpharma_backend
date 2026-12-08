<?php

namespace App\Http\Requests\Pharmacy;

use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Support\Phone;
use Closure;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/** Complément d'un dossier : seuls les champs et les pièces envoyés sont modifiés. */
class ApplicationRequest extends FormRequest
{
    public const DOCUMENTS = ['autorisation', 'carte_ordre', 'facade'];

    protected function prepareForValidation(): void
    {
        $clean = [];
        foreach (['phone' => Phone::normalize(...), 'agrement' => $this->upper(...), 'titulaire_ordre' => $this->upper(...), 'titulaire_email' => $this->lower(...), 'email' => $this->lower(...)] as $field => $normalize) {
            if ($this->has($field)) {
                $clean[$field] = $normalize($this->input($field));
            }
        }
        $this->merge($clean);
    }

    public function rules(): array
    {
        $optional = fn (array $rules) => ['sometimes', ...$rules];

        return array_map($optional, $this->fields($this->user()->pharmacy, $this->user())) + $this->commune() + array_map($optional, $this->documents());
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Entrez un numéro ivoirien à 10 chiffres.',
            'lat.between' => 'La position doit se trouver en Côte d\'Ivoire.',
            'lng.between' => 'La position doit se trouver en Côte d\'Ivoire.',
        ];
    }

    /** Colonnes de `pharmacies`, sans les pièces ni l'e-mail de connexion du titulaire. */
    public function pharmacyData(): array
    {
        $data = Arr::only($this->validated(), ['name', 'agrement', 'ville', 'commune', 'quartier', 'address', 'phone', 'email', 'lat', 'lng', 'titulaire', 'titulaire_ordre']);
        if (isset($data['ville'])) {
            $data['commune'] ??= $data['ville']; // hors d'Abidjan, la ville tient lieu de commune
        }

        return $data;
    }

    protected function fields(?Pharmacy $pharmacy = null, ?PharmacyUser $titulaire = null): array
    {
        return [
            'name' => ['required', 'string', 'max:120'],
            'agrement' => ['bail', 'required', 'string', 'max:60', $this->agrementIsFree($pharmacy)],
            'ville' => ['required', Rule::in(config('rapidpharma.villes'))],
            'quartier' => ['required', 'string', 'max:120'],
            'address' => ['nullable', 'string', 'max:200'],
            'phone' => ['bail', 'required', 'string', 'regex:'.Phone::ANY],
            'email' => ['required', 'string', 'email', 'max:190'],
            'lat' => ['required', 'numeric', 'between:4,11'],
            'lng' => ['required', 'numeric', 'between:-9,-2'],
            'titulaire' => ['required', 'string', 'max:120'],
            'titulaire_ordre' => ['required', 'string', 'max:40'],
            'titulaire_email' => ['bail', 'nullable', 'string', 'email', 'max:190', Rule::unique('pharmacy_users', 'email')->ignore($titulaire)], // sert à la connexion
        ];
    }

    protected function commune(): array
    {
        return ['commune' => ['exclude_unless:ville,Abidjan', 'required', Rule::in(config('rapidpharma.communes'))]];
    }

    protected function documents(): array
    {
        return [
            'autorisation' => ['required', 'file', 'mimes:pdf,jpg,png', 'max:5120'],
            'carte_ordre' => ['required', 'file', 'mimes:pdf,jpg,png', 'max:5120'],
            'facade' => ['required', 'file', 'mimes:jpg,png', 'max:5120'],
        ];
    }

    /** Seul un dossier déjà validé bloque le numéro : une fausse inscription en attente ne doit pas gêner la vraie pharmacie. */
    private function agrementIsFree(?Pharmacy $pharmacy): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) use ($pharmacy) {
            if (Pharmacy::where('agrement', $value)->whereIn('status', Pharmacy::VALIDATED)->whereKeyNot($pharmacy?->id ?? 0)->exists()) {
                $fail('Une pharmacie est déjà inscrite avec ce numéro d\'autorisation. Contactez RapidPharma.');
            }
        };
    }

    private function upper(mixed $value): mixed
    {
        return is_string($value) ? Str::upper(Str::squish($value)) : $value;
    }

    private function lower(mixed $value): mixed
    {
        return is_string($value) ? Str::lower(trim($value)) : $value;
    }
}
