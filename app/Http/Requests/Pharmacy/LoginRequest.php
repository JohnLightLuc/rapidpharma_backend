<?php

namespace App\Http\Requests\Pharmacy;

use App\Models\PharmacyUser;
use App\Support\OtpTarget;
use App\Support\Phone;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;

/** Connexion d'un membre de pharmacie par téléphone ou par e-mail. */
class LoginRequest extends FormRequest
{
    private ?PharmacyUser $member = null;

    protected function prepareForValidation(): void
    {
        $email = $this->input('email');
        $this->merge(array_filter([
            'phone' => Phone::normalize($this->input('phone')),
            'email' => is_string($email) ? Str::lower(trim($email)) : $email,
        ], fn ($value) => $value !== null));
    }

    public function rules(): array
    {
        return [
            'phone' => ['bail', 'required_without:email', 'prohibits:email', 'string', 'regex:'.Phone::MOBILE],
            'email' => ['bail', 'required_without:phone', 'string', 'email', 'max:190'],
        ];
    }

    public function messages(): array
    {
        return [
            'phone.regex' => 'Entrez un numéro mobile ivoirien à 10 chiffres (01, 05 ou 07).',
            'phone.required_without' => 'Entrez votre téléphone ou votre e-mail.',
            'email.required_without' => 'Entrez votre téléphone ou votre e-mail.',
            'phone.prohibits' => 'Envoyez le téléphone ou l\'e-mail, pas les deux.',
        ];
    }

    public function target(): OtpTarget
    {
        $field = $this->filled('email') ? 'email' : 'phone';
        $login = $this->validated($field);
        // L'e-mail n'est pas unique en base : s'il désigne plusieurs membres, il ne permet pas de se connecter.
        $members = PharmacyUser::where($field, $login)->where('active', true)->limit(2)->get();
        $this->member = $members->count() === 1 ? $members->first() : null;

        return OtpTarget::pharmacy($this->member, $login);
    }

    /** Membre trouvé par target(). */
    public function member(): PharmacyUser
    {
        return $this->member;
    }
}
