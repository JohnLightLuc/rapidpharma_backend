<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Resources\AdminResource;
use App\Services\AdminNotifier;
use App\Support\Phone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Profil de l'administrateur connecté : nom et téléphone, préférences de notification, sessions actives.
 * L'adresse e-mail sert d'identifiant de connexion par code : seul un super administrateur la change.
 */
class ProfileController extends Controller
{
    public function show(Request $request): JsonResponse
    {
        $admin = $request->user();

        return response()->json(['data' => (new AdminResource($admin))->resolve($request) + [
            'notification_prefs' => AdminNotifier::prefs($admin),
            'sessions' => $this->sessions($request),
        ]]);
    }

    public function update(Request $request): JsonResponse
    {
        $admin = $request->user();
        if ($request->filled('phone')) {
            $request->merge(['phone' => Phone::normalize($request->input('phone'))]);
        }
        $data = $request->validate([
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
            'phone' => ['sometimes', 'nullable', 'regex:/^0\d{9}$/'],
            'notification_prefs' => ['sometimes', 'array:'.implode(',', array_keys(AdminNotifier::DEFAULT_PREFS))],
            'notification_prefs.*' => ['boolean'],
        ], ['phone.regex' => 'Numéro à 10 chiffres, comme 0707070707.']);

        if (isset($data['notification_prefs'])) {
            $data['notification_prefs'] = array_map('boolval', $data['notification_prefs']) + AdminNotifier::prefs($admin);
        }
        $before = $admin->only('name', 'phone');
        $admin->update($data);
        if ($changed = array_keys(array_diff_assoc($admin->only('name', 'phone'), $before))) {
            $admin->audit('Profil modifié', null, ['fields' => $changed]);
        }

        return $this->show($request);
    }

    /** Ferme une autre session (appareil perdu, poste partagé). */
    public function revoke(Request $request, int $session): Response
    {
        abort_if($session === $request->user()->currentAccessToken()->id, 422, 'Utilisez « Se déconnecter » pour fermer cette session.');
        $request->user()->tokens()->whereKey($session)->firstOrFail()->delete();
        $request->user()->audit('Session déconnectée', null, ['session' => $session]);

        return response()->noContent();
    }

    /** Ferme toutes les sessions sauf celle-ci. */
    public function revokeOthers(Request $request): JsonResponse
    {
        $closed = $request->user()->tokens()->whereKeyNot($request->user()->currentAccessToken()->id)->delete();
        if ($closed) {
            $request->user()->audit('Autres sessions déconnectées', null, ['sessions' => $closed]);
        }

        return response()->json(['data' => ['closed' => $closed]]);
    }

    private function sessions(Request $request): array
    {
        $current = $request->user()->currentAccessToken()->id;

        return $request->user()->tokens()->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()))
            ->orderByDesc('last_used_at')->orderByDesc('id')->get()
            ->map(fn (PersonalAccessToken $t) => [
                'id' => $t->id,
                'current' => $t->id === $current,
                'device' => self::device($t->user_agent),
                'ip' => $t->ip,
                'created_at' => $t->created_at?->toIso8601String(),
                'last_used_at' => ($t->last_used_at ?? $t->created_at)?->toIso8601String(),
            ])->sortByDesc('current')->values()->all();
    }

    /** « Chrome · macOS » et le type d'appareil, lus dans l'en-tête User-Agent. */
    public static function device(?string $agent): array
    {
        $agent = (string) $agent;
        $browser = match (true) {
            str_contains($agent, 'Edg/') => 'Edge',
            str_contains($agent, 'OPR/') => 'Opera',
            str_contains($agent, 'Firefox/') => 'Firefox',
            str_contains($agent, 'Chrome/') => 'Chrome',
            str_contains($agent, 'Safari/') => 'Safari',
            default => null,
        };
        [$os, $kind] = match (true) {
            str_contains($agent, 'iPhone') => ['iPhone', 'phone'],
            str_contains($agent, 'iPad') => ['iPad', 'tablet'],
            str_contains($agent, 'Android') => ['Android', str_contains($agent, 'Mobile') ? 'phone' : 'tablet'],
            str_contains($agent, 'Mac OS X') => ['macOS', 'laptop'],
            str_contains($agent, 'Windows') => ['Windows', 'desktop'],
            str_contains($agent, 'Linux') => ['Linux', 'desktop'],
            default => [null, 'desktop'],
        };

        return ['label' => $browser || $os ? implode(' · ', array_filter([$browser, $os])) : 'Appareil inconnu', 'kind' => $kind];
    }
}
