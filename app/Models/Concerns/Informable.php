<?php

namespace App\Models\Concerns;

use App\Jobs\SendPushNotification;
use App\Models\PushDevice;
use App\Notifications\NotificationType;
use Illuminate\Database\Eloquent\Relations\MorphMany;
use Illuminate\Support\Str;

/** Compte qui reçoit des notifications dans son application, et en push sur ses appareils. À utiliser avec Notifiable. */
trait Informable
{
    public function pushDevices(): MorphMany
    {
        return $this->morphMany(PushDevice::class, 'owner');
    }

    /**
     * Notification affichée dans l'application, puis envoyée en push une fois la transaction validée (sauf type sans
     * push, voir NotificationType::isPushed).
     * $id : pour ne jamais envoyer deux fois la même. Les clés de $data sont décrites sur chaque NotificationType.
     */
    public function inform(NotificationType $type, string $title, string $body, array $data = [], ?string $id = null): void
    {
        $id ??= (string) Str::uuid();
        if ($this->notifications()->whereKey($id)->exists()) {
            return;
        }
        $this->notifications()->create(['id' => $id, 'type' => $type->value, 'data' => compact('title', 'body') + $data]);

        if ($type->isPushed() && $this->pushDevices()->exists()) {
            SendPushNotification::dispatch($id)->afterCommit();
        }
    }
}
