<?php

namespace App\Models\Concerns;

use Illuminate\Support\Str;

/** Compte qui reçoit des notifications dans son application. À utiliser avec Notifiable. */
trait Informable
{
    /** Notification affichée dans l'application. $id : pour ne jamais envoyer deux fois la même. */
    public function inform(string $type, string $title, string $body, array $data = [], ?string $id = null): void
    {
        $id ??= (string) Str::uuid();
        if ($this->notifications()->whereKey($id)->exists()) {
            return;
        }
        $this->notifications()->create(['id' => $id, 'type' => $type, 'data' => compact('title', 'body') + $data]);
    }
}
