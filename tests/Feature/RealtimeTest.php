<?php

namespace Tests\Feature;

use App\Events\ConversationChanged;
use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Temps réel des discussions : configuration, autorisation des canaux et événements. */
class RealtimeTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = '/api/v1/client';

    private const PRO = '/api/v1/pharmacy';

    private Client $client;

    private Pharmacy $pharmacy;

    private PharmacyUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00');
        config(['broadcasting.connections.reverb.key' => 'cle-publique', 'broadcasting.connections.reverb.secret' => 'secret']);
        $this->client = $this->patient('0700000001', 'RP-10001');
        $this->pharmacy = $this->pharmacy('OFF-0141');
        $this->member = $this->pharmacy->users()->sole();
    }

    public function test_apps_learn_where_to_connect(): void
    {
        $this->getJson('/api/v1/realtime')->assertOk()->assertExactJson(['data' => ['enabled' => false, 'url' => null]]);

        config(['broadcasting.default' => 'reverb', 'rapidpharma.realtime.url' => 'wss://api.rapidpharma.test/']);
        $this->getJson('/api/v1/realtime')->assertExactJson(['data' => ['enabled' => true, 'url' => 'wss://api.rapidpharma.test/app/cle-publique']]);

        // Connecté : le canal de sa liste de discussions en plus.
        $this->as($this->client)->getJson(self::CLIENT.'/realtime')->assertJsonPath('data.inbox', 'private-client.RP-10001')->assertJsonPath('data.enabled', true);
        $this->as($this->member)->getJson(self::PRO.'/realtime')->assertJsonPath('data.inbox', 'private-pharmacy.OFF-0141');
    }

    public function test_each_account_listens_only_to_its_own_list(): void
    {
        $auth = fn (string $base, string $channel) => $this->postJson("{$base}/realtime/auth", ['socket_id' => '1.2', 'channel_name' => $channel]);
        $this->as($this->client);
        $auth(self::CLIENT, 'private-client.RP-10001')->assertOk();
        $auth(self::CLIENT, 'private-client.RP-10002')->assertForbidden();
        $auth(self::CLIENT, 'private-pharmacy.OFF-0141')->assertForbidden();
        $this->as($this->member);
        $auth(self::PRO, 'private-pharmacy.OFF-0141')->assertOk();
        $auth(self::PRO, 'private-pharmacy.OFF-0200')->assertForbidden();
        $auth(self::PRO, 'private-client.RP-10001')->assertForbidden();
    }

    public function test_only_the_two_sides_can_listen_to_a_discussion(): void
    {
        $id = $this->ask();
        $channel = "private-conversation.{$id}";
        $expected = 'cle-publique:'.hash_hmac('sha256', "123.456:{$channel}", 'secret');

        $this->app['auth']->forgetGuards();
        $this->postJson(self::CLIENT.'/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertUnauthorized();
        $this->as($this->client)->postJson(self::CLIENT.'/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertOk()->assertExactJson(['auth' => $expected]);
        $this->as($this->member)->postJson(self::PRO.'/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertOk()->assertExactJson(['auth' => $expected]);

        $this->as($this->patient('0700000002', 'RP-10002'))->postJson(self::CLIENT.'/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertForbidden()->assertJsonPath('error', 'channel_forbidden');
        $this->as($this->pharmacy('OFF-0200')->users()->sole())->postJson(self::PRO.'/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertForbidden();
        $noChat = $this->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['reply']])->refresh();
        $this->as($noChat)->postJson(self::PRO.'/realtime/auth', ['socket_id' => '123.456', 'channel_name' => $channel])->assertForbidden()->assertJsonPath('right', 'chat');
        $this->as($this->client)->postJson(self::CLIENT.'/realtime/auth', ['socket_id' => '123.456', 'channel_name' => 'private-pharmacy.1'])->assertForbidden();
        $this->as($this->client)->postJson(self::CLIENT.'/realtime/auth', ['socket_id' => 'x', 'channel_name' => $channel])->assertJsonValidationErrors('socket_id');
    }

    public function test_each_change_is_announced_once_committed(): void
    {
        $id = $this->ask();
        Event::fake([ConversationChanged::class]);

        $this->as($this->member)->getJson(self::PRO."/conversations/{$id}")->assertOk(); // lecture : pas d'annonce
        $this->postJson(self::PRO."/conversations/{$id}/messages", ['body' => 'Oui, à 6 h d\'intervalle'], ['X-Socket-ID' => '123.456'])->assertOk();
        $this->postJson(self::PRO."/conversations/{$id}/close")->assertOk();
        $this->postJson(self::PRO."/conversations/{$id}/reopen")->assertOk();
        $this->postJson(self::PRO."/conversations/{$id}/reopen")->assertConflict(); // annulé : pas d'annonce

        $reasons = [];
        $sockets = [];
        Event::assertDispatched(ConversationChanged::class, function (ConversationChanged $event) use ($id, &$reasons, &$sockets) {
            $reasons[] = $event->reason;
            $sockets[] = $event->socket;

            return $event->conversationId === $id
                && array_map(fn ($channel) => $channel->name, $event->broadcastOn()) === ["private-conversation.{$id}", 'private-client.RP-10001', 'private-pharmacy.OFF-0141']
                && $event->broadcastWith() === ['conversation' => $id, 'reason' => $event->reason];
        });
        $this->assertSame(['message', 'closed', 'reopened'], $reasons);
        $this->assertSame(['123.456', null, null], $sockets, 'l\'appareil qui envoie ne reçoit pas sa propre annonce');
    }

    public function test_message_is_saved_even_when_the_realtime_server_is_down(): void
    {
        $id = $this->ask();
        config(['broadcasting.default' => 'reverb', 'broadcasting.connections.reverb.app_id' => 'rapidpharma', 'broadcasting.connections.reverb.options' => ['host' => '127.0.0.1', 'port' => 1, 'scheme' => 'http', 'useTLS' => false]]);
        $this->as($this->member)->postJson(self::PRO."/conversations/{$id}/messages", ['body' => 'Toujours là'])->assertOk();
        $this->assertSame('Toujours là', $this->client->conversations()->sole()->messages()->latest('id')->first()->body);
    }

    private function ask(): int
    {
        $this->client->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-31']);

        return $this->as($this->client)->postJson(self::CLIENT.'/conversations', ['topic' => 'Interaction entre médicaments', 'product' => 'Doliprane', 'body' => 'Puis-je les associer ?', 'lat' => 5.34, 'lng' => -4.0])->assertCreated()->json('data.id');
    }

    private function as(Client|PharmacyUser $account): static
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($account);

        return $this;
    }

    private function patient(string $phone, string $id): Client
    {
        return Client::create(['public_id' => $id, 'phone' => $phone, 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
    }

    private function pharmacy(string $code): Pharmacy
    {
        $pharmacy = Pharmacy::create(['code' => $code, 'name' => $code, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active', 'lat' => 5.35, 'lng' => -4.0])->refresh();
        $pharmacy->users()->create(['name' => "Dr {$code}", 'phone' => '01000'.substr($code, -4).'0', 'role' => 'titulaire', 'rights' => []]);

        return $pharmacy;
    }
}
