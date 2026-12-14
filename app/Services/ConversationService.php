<?php

namespace App\Services;

use App\Events\ConversationChanged;
use App\Exceptions\ApiException;
use App\Models\Article;
use App\Models\Client;
use App\Models\Conversation;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Notifications\NotificationType;
use App\Support\Geo;
use App\Support\Journal;
use App\Support\Photo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Throwable;

/** Discussions entre un patient abonné et une pharmacie (RO-50). */
class ConversationService
{
    /** La question part à la pharmacie active et disponible la plus proche. */
    public function open(Client $client, array $data, float $lat, float $lng): Conversation
    {
        $pharmacy = Pharmacy::where('status', 'active')->where('available', true)->whereNotNull('lat')->whereNotNull('lng')->get()
            ->sortBy(fn (Pharmacy $pharmacy) => Geo::distance($lat, $lng, (float) $pharmacy->lat, (float) $pharmacy->lng))->first()
            ?? throw new ApiException(404, 'no_pharmacy', "Aucune pharmacie n'est disponible pour l'instant. Réessayez plus tard.");
        if (isset($data['article_id']) && ! Article::visible()->whereKey($data['article_id'])->exists()) {
            $data['article_id'] = null; // retiré entre-temps : la question reste valable
        }

        return DB::transaction(function () use ($client, $data, $pharmacy) {
            $conversation = $client->conversations()->create(['pharmacy_id' => $pharmacy->id, 'topic' => $data['topic'], 'product' => $data['product'] ?? null, 'article_id' => $data['article_id'] ?? null])->refresh();
            $this->send($conversation, $client, ['body' => $data['body'], 'photo' => null, 'kind' => 'photo']);

            return $conversation;
        });
    }

    /** @param  array{body: ?string, photo: mixed, kind: string}  $message */
    public function send(Conversation $conversation, Client|PharmacyUser $from, array $message): void
    {
        if ($from instanceof PharmacyUser) {
            $from->pharmacy->ensureActive();
        }
        $path = $message['photo'] ? Photo::store($message['photo'], 'conversations') : null;

        try {
            DB::transaction(function () use ($conversation, $from, $message, $path) {
                $this->lock($conversation);
                $this->ensure($conversation, 'open');
                $conversation->messages()->create([
                    'from' => $from instanceof Client ? 'client' : 'pharmacy',
                    'pharmacy_user_id' => $from instanceof PharmacyUser ? $from->id : null,
                    'body' => $message['body'],
                    'attachment_path' => $path,
                    'attachment_kind' => $path ? $message['kind'] : null,
                ]);
                // Le journal garde une ligne par réponse au patient, pas une par message.
                if ($from instanceof PharmacyUser && $conversation->messages()->latest('id')->skip(1)->value('from') !== 'pharmacy') {
                    $from->log('Discussion répondue', target: "#{$conversation->id}", details: Journal::conversation($conversation));
                }
                $unread = $from instanceof Client ? 'unread_pharmacy' : 'unread_client';
                if ($conversation->$unread === 0) {
                    $this->inform($conversation, $from); // une seule notification pour plusieurs messages non lus
                }
                $conversation->update([$unread => $conversation->$unread + 1, 'last_message_at' => now()]);
                $this->broadcast($conversation, ConversationChanged::MESSAGE);
            });
        } catch (Throwable $e) {
            if ($path) {
                Storage::delete($path);
            }

            throw $e;
        }
    }

    /** @param  string  $reader  client ou pharmacy */
    public function read(Conversation $conversation, string $reader): void
    {
        $column = "unread_{$reader}";
        if ($conversation->$column === 0) {
            return;
        }
        DB::transaction(function () use ($conversation, $reader, $column) {
            $this->lock($conversation);
            $conversation->messages()->where('from', '!=', $reader)->whereNull('read_at')->update(['read_at' => now()]);
            $conversation->update([$column => 0]);
        });
    }

    /** Les ordonnances échangées sont supprimées, comme après une recherche. */
    public function close(Conversation $conversation, PharmacyUser $by): void
    {
        $files = DB::transaction(function () use ($conversation, $by) {
            $this->lock($conversation);
            $this->ensure($conversation, 'open');
            $conversation->update(['status' => 'closed', 'closed_at' => now(), 'closed_by' => $by->id]);
            $prescriptions = $conversation->messages()->where('attachment_kind', 'ordonnance')->whereNotNull('attachment_path');
            $files = $prescriptions->pluck('attachment_path')->all();
            $prescriptions->update(['attachment_path' => null]);
            $by->log('Discussion clôturée', target: "#{$conversation->id}", details: Journal::conversation($conversation));
            $this->broadcast($conversation, ConversationChanged::CLOSED);

            return $files;
        });
        Storage::delete($files);
    }

    public function reopen(Conversation $conversation, PharmacyUser $by): void
    {
        DB::transaction(function () use ($conversation, $by) {
            $this->lock($conversation);
            $this->ensure($conversation, 'closed');
            $conversation->update(['status' => 'open', 'closed_at' => null, 'closed_by' => null]);
            $by->log('Discussion rouverte', target: "#{$conversation->id}", details: Journal::conversation($conversation));
            $this->broadcast($conversation, ConversationChanged::REOPENED);
        });
    }

    /**
     * Prévient en temps réel, une fois la transaction validée, sauf l'appareil qui a fait l'action (en-tête
     * X-Socket-ID) : il a déjà la réponse. Sans serveur temps réel joignable, l'action réussit quand même : les
     * applications relisent la discussion toutes les 10 s quand le temps réel est coupé.
     */
    private function broadcast(Conversation $conversation, string $reason): void
    {
        $event = new ConversationChanged($conversation->id, $reason, $conversation->client->public_id, $conversation->pharmacy->code);
        DB::afterCommit(fn () => rescue(fn () => event($event->dontBroadcastToCurrentUser())));
    }

    private function lock(Conversation $conversation): void
    {
        $conversation->setRawAttributes(Conversation::lockForUpdate()->findOrFail($conversation->id)->getAttributes(), true);
    }

    private function ensure(Conversation $conversation, string $status): void
    {
        if ($conversation->status !== $status) {
            throw $status === 'open'
                ? new ApiException(409, 'conversation_closed', 'Cette discussion est clôturée.')
                : new ApiException(409, 'conversation_open', "Cette discussion n'est pas clôturée.");
        }
    }

    /** Le contenu du message, qui touche à la santé, n'est pas repris dans la notification. */
    private function inform(Conversation $conversation, Client|PharmacyUser $from): void
    {
        $data = ['conversation' => $conversation->id];
        if ($from instanceof PharmacyUser) {
            $conversation->client->inform(NotificationType::ConversationMessage, 'Un pharmacien vous a répondu', $from->pharmacy->name, $data);

            return;
        }
        $conversation->pharmacy->informTeam('chat', NotificationType::ConversationMessage, "Message d'un patient", (string) $conversation->topic, $data);
    }
}
