<?php

namespace App\Push;

use App\Notifications\NotificationType;

/** Push à envoyer à un appareil : texte affiché, type et données pour ouvrir le bon écran. */
final readonly class PushMessage
{
    /** @param  array<string, string>  $data  clés de la notification, déjà converties en texte (FCM n'accepte que des chaînes) */
    public function __construct(
        public string $token,
        public string $platform,
        public NotificationType $type,
        public string $notificationId,
        public string $title,
        public string $body,
        public array $data = [],
        public bool $sound = true,
        public bool $vibration = true,
    ) {}

    /** Charge utile `data` : type, identifiant de la notification (à marquer comme lue) et clés du type. */
    public function payload(): array
    {
        return ['type' => $this->type->value, 'notification_id' => $this->notificationId] + $this->data;
    }
}
