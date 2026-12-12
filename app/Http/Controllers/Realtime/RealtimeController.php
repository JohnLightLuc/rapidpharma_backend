<?php

namespace App\Http\Controllers\Realtime;

use App\Events\ConversationChanged;
use App\Exceptions\ApiException;
use App\Http\Controllers\Controller;
use App\Models\Client;
use App\Models\Conversation;
use App\Models\PharmacyUser;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Temps réel des discussions (Reverb, protocole Pusher) : configuration publique et autorisation des canaux.
 * Sans temps réel, les applications relisent les discussions toutes les 10 s. Voir docs/api-realtime.md.
 */
class RealtimeController extends Controller
{
    private const CONVERSATION = '/^private-conversation\.(\d+)$/';

    /** Où se connecter. `enabled` faux : pas de serveur temps réel, les applications relisent régulièrement. */
    public function config(): JsonResponse
    {
        return response()->json(['data' => $this->connection()]);
    }

    /** Où se connecter, et le canal de la liste des discussions du compte (`inbox`). */
    public function mine(Request $request): JsonResponse
    {
        $user = $request->user();
        $inbox = $user instanceof Client ? ConversationChanged::clientInbox($user->public_id) : ConversationChanged::pharmacyInbox($user->pharmacy->code);

        return response()->json(['data' => $this->connection() + ['inbox' => "private-{$inbox}"]]);
    }

    /** @return array{enabled: bool, url: ?string} */
    private function connection(): array
    {
        $key = config('broadcasting.connections.reverb.key');
        $enabled = config('broadcasting.default') === 'reverb' && filled($key) && filled(config('rapidpharma.realtime.url'));

        return ['enabled' => $enabled, 'url' => $enabled ? rtrim(config('rapidpharma.realtime.url'), '/')."/app/{$key}" : null];
    }

    /**
     * Abonnement à `private-conversation.{id}` (le patient de la discussion, ou un membre de sa pharmacie) ou à la liste
     * des discussions du compte (`private-client.{RP-…}`, `private-pharmacy.{OFF-…}`). Routes protégées par le droit
     * « chat » côté pharmacie. Réponse attendue par le protocole Pusher : `{auth: "clé:signature"}`.
     */
    public function auth(Request $request): JsonResponse
    {
        $data = $request->validate([
            'socket_id' => ['required', 'string', 'max:50', 'regex:/^\d+\.\d+$/'],
            'channel_name' => ['required', 'string', 'max:100'],
        ]);
        $user = $request->user();
        $inbox = $user instanceof Client ? ConversationChanged::clientInbox($user->public_id) : ConversationChanged::pharmacyInbox($user->pharmacy->code);
        if (preg_match(self::CONVERSATION, $data['channel_name'], $match)) {
            $this->conversation($user, (int) $match[1]);
        } elseif ($data['channel_name'] !== "private-{$inbox}") {
            throw new ApiException(403, 'channel_forbidden', "Vous n'avez pas accès à ce canal.");
        }

        $key = config('broadcasting.connections.reverb.key');
        $signature = hash_hmac('sha256', "{$data['socket_id']}:{$data['channel_name']}", (string) config('broadcasting.connections.reverb.secret'));

        return response()->json(['auth' => "{$key}:{$signature}"]);
    }

    private function conversation(Client|PharmacyUser $user, int $id): Conversation
    {
        $conversations = $user instanceof Client ? $user->conversations() : $user->pharmacy->conversations();

        return $conversations->find($id) ?? throw new ApiException(403, 'channel_forbidden', "Vous n'avez pas accès à cette discussion.");
    }
}
