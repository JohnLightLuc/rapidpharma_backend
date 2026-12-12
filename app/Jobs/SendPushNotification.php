<?php

namespace App\Jobs;

use App\Models\Client;
use App\Models\PharmacyUser;
use App\Models\PushDevice;
use App\Notifications\NotificationType;
use App\Push\PushMessage;
use App\Push\PushResult;
use App\Push\PushSender;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Notifications\DatabaseNotification;
use Throwable;

/**
 * Envoie une notification de l'application en push, à chaque appareil connecté du compte.
 *
 * Un appareil en échec passager est retenté seul (au plus 3 fois), pour ne pas envoyer deux fois le même push
 * aux autres. Un jeton périmé supprime l'appareil.
 */
class SendPushNotification implements ShouldQueue
{
    use Queueable;

    public const MAX_ATTEMPTS = 3;

    /** @param  list<int>|null  $deviceIds  appareils à retenter ; null : tous ceux du compte */
    public function __construct(public string $notificationId, public ?array $deviceIds = null, public int $attempt = 1) {}

    public function handle(PushSender $sender): void
    {
        $notification = DatabaseNotification::find($this->notificationId);
        $type = $notification ? NotificationType::tryFrom($notification->type) : null;
        $account = $notification?->notifiable;
        if (! $type || ! $this->wantsPush($account, $type)) {
            return;
        }

        $devices = $account->pushDevices()->when($this->deviceIds !== null, fn ($query) => $query->whereKey($this->deviceIds))->get();
        $failed = [];
        foreach ($devices as $device) {
            try {
                if ($sender->send($this->message($device, $notification, $type)) === PushResult::InvalidToken) {
                    $device->delete();
                }
            } catch (Throwable $e) {
                report($e);
                $failed[] = $device->id;
            }
        }

        if ($failed && $this->attempt < self::MAX_ATTEMPTS) {
            self::dispatch($this->notificationId, $failed, $this->attempt + 1)->delay(now()->addSeconds(30 * $this->attempt));
        }
    }

    /** Compte actif, et pour un patient, type que son réglage n'a pas coupé. */
    private function wantsPush(mixed $account, NotificationType $type): bool
    {
        return match (true) {
            $account instanceof Client => $account->status === 'active' && ! $account->anonymized_at
                && ($type->preference() === null || $account->{$type->preference()}),
            $account instanceof PharmacyUser => (bool) $account->active,
            default => false,
        };
    }

    private function message(PushDevice $device, DatabaseNotification $notification, NotificationType $type): PushMessage
    {
        ['title' => $title, 'body' => $body] = $notification->data + ['title' => '', 'body' => ''];
        $data = collect($notification->data)->except(['title', 'body'])->reject(fn ($value) => $value === null)
            ->map(fn ($value) => is_scalar($value) ? (is_bool($value) ? ($value ? '1' : '0') : (string) $value) : json_encode($value))
            ->all();

        return new PushMessage($device->token, $device->platform, $type, $notification->id, (string) $title, (string) $body, $data, $device->sound, $device->vibration);
    }
}
