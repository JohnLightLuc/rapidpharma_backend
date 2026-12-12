<?php

namespace App\Http\Controllers;

use App\Models\PushDevice;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Appareils qui reçoivent les push du compte connecté, patient ou membre de pharmacie.
 * L'appareil est lié à la session : la déconnexion le supprime.
 */
class PushDeviceController extends Controller
{
    /**
     * Enregistre le jeton Firebase de l'appareil, à chaque ouverture de l'application et quand Firebase le renouvelle.
     * `sound` et `vibration` (par défaut : oui) : réglages de l'application, appliqués à chaque push.
     */
    public function store(Request $request): Response
    {
        $data = $request->validate([
            'token' => ['required', 'string', 'max:512'],
            'platform' => ['required', 'in:ios,android'],
            'sound' => ['sometimes', 'boolean'],
            'vibration' => ['sometimes', 'boolean'],
        ]);
        $account = $request->user();
        $session = $account->currentAccessToken();

        // Un jeton suit l'appareil : s'il passe à un autre compte, il quitte l'ancien.
        PushDevice::updateOrCreate(['token' => $data['token']], [
            'owner_type' => $account->getMorphClass(),
            'owner_id' => $account->getKey(),
            'platform' => $data['platform'],
            'sound' => $data['sound'] ?? true,
            'vibration' => $data['vibration'] ?? true,
            'personal_access_token_id' => $session instanceof PersonalAccessToken ? $session->getKey() : null,
            'last_seen_at' => now(),
        ]);

        return response()->noContent();
    }

    /** Arrête les push sur cet appareil sans fermer la session (notifications coupées dans l'application). */
    public function destroy(Request $request): Response
    {
        $token = $request->validate(['token' => ['required', 'string', 'max:512']])['token'];
        $request->user()->pushDevices()->where('token', $token)->delete();

        return response()->noContent();
    }
}
