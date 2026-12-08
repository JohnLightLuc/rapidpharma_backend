<?php

namespace App\Support;

use App\Models\Admin;
use App\Models\AdminOtp;
use App\Models\ClientOtp;
use App\Models\PharmacyUser;
use App\Models\PharmacyUserOtp;
use Illuminate\Database\Eloquent\Model;

/** À qui appartient un code : table, propriétaire et identifiant saisi. */
class OtpTarget
{
    /**
     * @param  class-string<Model>  $model
     * @param  ?array  $owner  null si aucun compte ne correspond : rien n'est envoyé, mais les réponses sont identiques
     * @param  string  $login  numéro à 10 chiffres ou e-mail
     */
    private function __construct(public readonly string $model, public readonly ?array $owner, public readonly string $login) {}

    /** Numéro seul, avec ou sans compte : connexion d'un patient, inscription d'un patient ou d'une pharmacie. */
    public static function phone(string $phone): self
    {
        return new self(ClientOtp::class, ['phone' => $phone], $phone);
    }

    public static function pharmacy(?PharmacyUser $user, string $login): self
    {
        return new self(PharmacyUserOtp::class, $user ? ['pharmacy_user_id' => $user->id] : null, $login);
    }

    public static function admin(?Admin $admin, string $email): self
    {
        return new self(AdminOtp::class, $admin ? ['admin_id' => $admin->id] : null, $email);
    }

    public function key(string $prefix): string
    {
        return "{$prefix}:".class_basename($this->model).":{$this->login}";
    }

    public function isEmail(): bool
    {
        return str_contains($this->login, '@');
    }
}
