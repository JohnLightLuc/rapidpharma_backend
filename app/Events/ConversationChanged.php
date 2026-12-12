<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Une discussion a changé : nouveau message, clôture ou réouverture.
 *
 * Envoyé en temps réel (Reverb) sur `private-conversation.{id}`, pour l'écran de la discussion, et sur la liste des
 * discussions de chaque côté : `private-client.{RP-…}` et `private-pharmacy.{OFF-…}` (membres « chat »).
 * L'appareil auteur de l'action (en-tête X-Socket-ID) ne le reçoit pas. Le message lui-même n'est pas diffusé :
 * l'application relit la discussion (`GET conversations/{id}`), qui garde les règles d'accès, les liens signés des
 * photos et le marquage « lu ». « En train d'écrire » passe directement d'un appareil à l'autre (événement client
 * `client-typing`), sans l'API. Raisons et protocole : docs/api-realtime.md.
 */
class ConversationChanged implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    public const MESSAGE = 'message';

    public const CLOSED = 'closed';

    public const REOPENED = 'reopened';

    /**
     * @param  string  $clientId  identifiant public du patient (`RP-…`)
     * @param  string  $pharmacyCode  code de la pharmacie (`OFF-…`)
     */
    public function __construct(public int $conversationId, public string $reason, public string $clientId, public string $pharmacyCode) {}

    /** @return list<PrivateChannel> la discussion ouverte, et la liste des discussions de chaque côté */
    public function broadcastOn(): array
    {
        return [
            new PrivateChannel(self::channel($this->conversationId)),
            new PrivateChannel(self::clientInbox($this->clientId)),
            new PrivateChannel(self::pharmacyInbox($this->pharmacyCode)),
        ];
    }

    public function broadcastAs(): string
    {
        return 'conversation.changed';
    }

    /** @return array{conversation: int, reason: string} */
    public function broadcastWith(): array
    {
        return ['conversation' => $this->conversationId, 'reason' => $this->reason];
    }

    /** Nom du canal, sans le préfixe `private-` ajouté par le protocole. */
    public static function channel(int $conversationId): string
    {
        return "conversation.{$conversationId}";
    }

    /** Liste des discussions d'un patient : toutes ses discussions. */
    public static function clientInbox(string $clientId): string
    {
        return "client.{$clientId}";
    }

    /** Liste des discussions d'une pharmacie, pour ses membres « chat ». */
    public static function pharmacyInbox(string $pharmacyCode): string
    {
        return "pharmacy.{$pharmacyCode}";
    }
}
