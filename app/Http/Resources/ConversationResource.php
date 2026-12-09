<?php

namespace App\Http\Resources;

use App\Models\Client;
use App\Models\Conversation;
use App\Models\ConversationMessage;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Storage;

/**
 * Discussion. La pharmacie ne voit que le numéro masqué du patient.
 *
 * @mixin Conversation
 */
class ConversationResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        $patient = $request->user() instanceof Client;

        return [
            ...$this->only('id', 'topic', 'product', 'article_id', 'status'),
            'with' => $patient ? $this->pharmacy->only('code', 'name') : ['name' => $this->client->maskedPhone()],
            'unread' => $patient ? $this->unread_client : $this->unread_pharmacy,
            'last_message' => $this->whenLoaded('lastMessage', fn () => $this->message($this->lastMessage)),
            'messages' => $this->whenLoaded('messages', fn () => $this->messages->map($this->message(...))),
            'closed_by' => $this->whenLoaded('closer', fn () => $this->closer?->name),
            'closed_at' => $this->closed_at?->toIso8601String(),
            'last_message_at' => $this->last_message_at?->toIso8601String(),
        ];
    }

    private function message(ConversationMessage $message): array
    {
        return [
            'id' => $message->id,
            'from' => $message->from,
            'author' => $message->author?->name,
            'body' => $message->body,
            'attachment_kind' => $message->attachment_kind,
            'attachment_url' => $message->attachment_path ? Storage::temporaryUrl($message->attachment_path, now()->addMinutes(15)) : null,
            'read' => $message->read_at !== null,
            'sent_at' => $message->created_at->toIso8601String(),
        ];
    }
}
