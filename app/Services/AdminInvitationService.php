<?php

namespace App\Services;

use App\Exceptions\ApiException;
use App\Models\Admin;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/** Invitation d'un administrateur, valable 48 h (RG-07). Seule l'empreinte du lien est gardée en base. */
class AdminInvitationService
{
    /** @param ?string $message mot d'accueil de la personne qui invite, ajouté à l'e-mail */
    public function send(Admin $admin, ?string $message = null): void
    {
        $token = Str::random(48);
        $hours = config('rapidpharma.admin.invitation');
        $admin->update(['invite_token' => $this->hash($token), 'invite_expires_at' => now()->addHours($hours)]);

        $link = rtrim(config('rapidpharma.backoffice_url'), '/')."/invitation/{$token}";
        $role = config("roles.{$admin->role}.label");
        $note = $message ? "\n\n« ".trim($message).' »' : '';
        try {
            Mail::raw(
                "Bonjour {$admin->name},\n\nVous êtes invité à rejoindre le back office RapidPharma avec le rôle « {$role} ».{$note}\n\nActivez votre compte sous {$hours} h :\n{$link}\n\nSi vous n'attendiez pas cette invitation, ignorez ce message.",
                fn ($mail) => $mail->to($admin->email)->subject('Invitation au back office RapidPharma'),
            );
        } catch (Throwable $e) {
            report($e);

            throw new ApiException(503, 'invitation_not_sent', "L'invitation n'a pas pu être envoyée. Renvoyez-la dans un instant.");
        }
    }

    public function accept(string $token): ?Admin
    {
        $admin = Admin::where('invite_token', $this->hash($token))->where('status', 'invited')->where('invite_expires_at', '>', now())->first();
        if ($admin) {
            $admin->update(['status' => 'active', 'invite_token' => null, 'invite_expires_at' => null]);
            $admin->audit('Invitation acceptée', $admin->email);
        }

        return $admin;
    }

    private function hash(string $token): string
    {
        return hash('sha256', $token);
    }
}
