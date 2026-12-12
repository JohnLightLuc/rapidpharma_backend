<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/**
 * Une discussion a changé : nouveau message, messages lus, clôture ou réouverture.
 *
 * Envoyé en temps réel sur `private-conversation.{id}` (Reverb) au patient et aux membres « chat » de la pharmacie.
 * Le message lui-même n'est pas diffusé : l'application relit la discussion (`GET conversations/{id}`), qui garde les
 * règles d'accès, les liens signés des photos et le marquage « lu ». Liste des raisons : docs/api-realtime.md.
 */
class ConversationChanged implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    public const MESSAGE = 'message';

    public const READ = 'read';

    public const CLOSED = 'closed';

    public const REOPENED = 'reopened';

    public function __construct(public int $conversationId, public string $reason) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel(self::channel($this->conversationId));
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
}
