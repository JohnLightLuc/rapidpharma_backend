<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\PushDevice;
use App\Models\SearchCode;
use App\Notifications\NotificationType;
use App\Push\PushSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use RuntimeException;
use Tests\TestCase;

/** Appareils, envoi par Firebase et nouveaux événements qui préviennent les pharmacies. */
class PushNotificationTest extends TestCase
{
    use RefreshDatabase;

    private const FCM = 'https://fcm.googleapis.com/v1/projects/rapidpharma-test/messages:send';

    private Client $client;

    /** Jetons d'appareil que FCM ne connaît plus, ou qui échouent passagèrement. */
    private array $unregistered = [];

    private array $failing = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya', 'wallet' => 500])->refresh();
        $this->fakeFirebase();
    }

    // --- Appareils

    public function test_device_is_registered_moved_to_the_new_account_and_removed(): void
    {
        $this->register($this->client, 'tok-1')->assertNoContent();
        $this->register($this->client, 'tok-1', 'ios')->assertNoContent(); // renouvellement : pas de doublon
        $this->assertDatabaseCount('push_devices', 1);
        $this->assertDatabaseHas('push_devices', ['token' => 'tok-1', 'platform' => 'ios', 'owner_type' => 'client', 'owner_id' => $this->client->id]);

        $member = $this->pharmacy('OFF-0001')->titulaireAccount()->sole();
        $this->as($member)->putJson('/api/v1/pharmacy/devices', ['token' => 'tok-1', 'platform' => 'android'])->assertNoContent();
        $this->assertDatabaseHas('push_devices', ['token' => 'tok-1', 'owner_type' => 'pharmacy_user', 'owner_id' => $member->id]);

        $this->as($member)->deleteJson('/api/v1/pharmacy/devices', ['token' => 'tok-1'])->assertNoContent();
        $this->assertDatabaseCount('push_devices', 0);
        $this->register($this->client, 'tok-2', 'windows')->assertUnprocessable()->assertJsonValidationErrors('platform');

        $this->as($member)->putJson('/api/v1/pharmacy/devices', ['token' => 'tok-3', 'platform' => 'android', 'sound' => false, 'vibration' => true])->assertNoContent();
        $this->assertDatabaseHas('push_devices', ['token' => 'tok-3', 'sound' => false, 'vibration' => true]);
        $this->register($this->client, 'tok-4')->assertNoContent();
        $this->assertDatabaseHas('push_devices', ['token' => 'tok-4', 'sound' => true, 'vibration' => true]);
    }

    public function test_logging_out_stops_the_push_on_this_device(): void
    {
        $token = $this->client->createToken('mobile')->plainTextToken;
        $this->withToken($token)->putJson('/api/v1/client/devices', ['token' => 'tok-1', 'platform' => 'android'])->assertNoContent();
        $this->withToken($token)->postJson('/api/v1/client/auth/logout')->assertNoContent();

        $this->assertDatabaseCount('push_devices', 0);
    }

    // --- Envoi

    public function test_notification_is_pushed_to_every_device_with_its_type_and_data(): void
    {
        $this->device($this->client, 'tok-android');
        $this->device($this->client, 'tok-ios', 'ios');

        $this->client->inform(NotificationType::ReservationConfirmed, 'Produits mis de côté', 'Code de retrait : RX7 K41.', ['reservation' => 12, 'search' => 'RQ-1', 'note' => null]);

        $id = $this->client->notifications()->sole()->id;
        $sent = $this->pushes();
        $this->assertSame(['tok-android', 'tok-ios'], $sent->pluck('token')->sort()->values()->all());
        $message = $sent->firstWhere('token', 'tok-android');
        $this->assertSame(['title' => 'Produits mis de côté', 'body' => 'Code de retrait : RX7 K41.'], $message['notification']);
        $this->assertSame(['type' => 'reservation.confirmed', 'notification_id' => $id, 'reservation' => '12', 'search' => 'RQ-1'], $message['data']);
        $this->assertSame('pushnotification', $message['android']['notification']['channel_id']);
        Http::assertSent(fn (Request $request) => str_starts_with($request->url(), 'https://oauth2.googleapis.com') && str_contains($request->body(), 'jwt-bearer'));
    }

    public function test_every_push_rings_with_the_rapidpharma_sound_and_requests_break_through(): void
    {
        $member = $this->pharmacy('OFF-0001')->titulaireAccount()->sole();
        $this->device($member, 'tok-pro', 'ios');

        $member->inform(NotificationType::RequestNew, 'Nouvelle requête', 'Un patient attend.', ['request' => 3, 'search' => 'RQ-1']);
        $member->inform(NotificationType::GardePlanned, 'Planning de garde publié', 'Semaine du 12.');

        [$request, $garde] = $this->pushes()->all();
        $this->assertSame(['channel_id' => 'pushnotification', 'sound' => 'alert', 'default_vibrate_timings' => true, 'tag' => $member->notifications()->where('type', 'request.new')->sole()->id], $request['android']['notification']);
        $this->assertSame(['sound' => 'alert.caf', 'interruption-level' => 'time-sensitive'], (array) $request['apns']['payload']['aps']);
        $this->assertSame(['sound' => 'alert.caf'], (array) $garde['apns']['payload']['aps']);
    }

    public function test_sound_and_vibration_chosen_in_the_app_pick_the_android_channel(): void
    {
        $member = $this->pharmacy('OFF-0001')->titulaireAccount()->sole();
        foreach (['tok-vibe' => [false, true], 'tok-sound' => [true, false], 'tok-silent' => [false, false]] as $token => [$sound, $vibration]) {
            $member->pushDevices()->create(['token' => $token, 'platform' => 'android', 'sound' => $sound, 'vibration' => $vibration]);
        }
        $member->pushDevices()->create(['token' => 'tok-ios-silent', 'platform' => 'ios', 'sound' => false, 'vibration' => true]);

        $member->inform(NotificationType::ReservationNew, 'Mise de côté à confirmer', 'Confirmez-la.', ['reservation' => 1]);

        $sent = $this->pushes()->keyBy('token');
        $this->assertSame('rp_vibration', $sent['tok-vibe']['android']['notification']['channel_id']);
        $this->assertArrayNotHasKey('sound', $sent['tok-vibe']['android']['notification']);
        $this->assertSame('rp_sound', $sent['tok-sound']['android']['notification']['channel_id']);
        $this->assertSame('rp_silent', $sent['tok-silent']['android']['notification']['channel_id']);
        $this->assertSame(['interruption-level' => 'time-sensitive'], (array) $sent['tok-ios-silent']['apns']['payload']['aps']);
    }

    public function test_patient_settings_mute_the_push_but_keep_the_notification(): void
    {
        $this->device($this->client, 'tok-1');
        $this->client->update(['notify_searches' => false]);

        $this->client->inform(NotificationType::SearchAnswered, 'Vos produits sont disponibles', 'Pharmacie A a répondu.', ['search' => 'RQ-1']);
        $this->client->inform(NotificationType::WalletCredit, 'Porte-monnaie crédité', '500 FCFA.', ['amount' => 500]);

        $this->assertDatabaseCount('notifications', 2);
        $this->assertSame(['wallet.credit'], $this->pushes()->pluck('data.type')->all());
    }

    public function test_nothing_is_queued_without_a_device_and_nothing_is_pushed_when_the_transaction_fails(): void
    {
        $this->client->inform(NotificationType::WalletCredit, 'Porte-monnaie crédité', '500 FCFA.');
        $this->device($this->client, 'tok-1');
        try {
            DB::transaction(function () {
                $this->client->inform(NotificationType::WalletCredit, 'Porte-monnaie crédité', '500 FCFA.');
                throw new RuntimeException('annulé');
            });
        } catch (RuntimeException) {
            // la notification et son push sont annulés avec la transaction
        }

        $this->assertCount(0, $this->pushes());
        $this->assertDatabaseCount('notifications', 1);
    }

    public function test_unknown_token_forgets_the_device_and_a_failing_one_is_retried_alone(): void
    {
        $this->device($this->client, 'tok-good');
        $this->device($this->client, 'tok-gone');
        $this->device($this->client, 'tok-flaky');
        $this->unregistered = ['tok-gone'];
        $this->failing = ['tok-flaky'];

        $this->client->inform(NotificationType::WalletCredit, 'Porte-monnaie crédité', '500 FCFA.');

        $this->assertSame(['tok-flaky', 'tok-good'], $this->client->pushDevices()->orderBy('token')->pluck('token')->all());
        $tries = $this->pushes()->countBy('token');
        $this->assertSame(1, $tries['tok-good']);
        $this->assertSame(1, $tries['tok-gone']);
        $this->assertSame(3, $tries['tok-flaky']); // MAX_ATTEMPTS, puis abandon
    }

    public function test_log_driver_is_used_without_firebase(): void
    {
        config(['rapidpharma.push.driver' => 'log']);
        $this->app->forgetInstance(PushSender::class);
        $this->device($this->client, 'tok-1');

        $this->client->inform(NotificationType::WalletCredit, 'Porte-monnaie crédité', '500 FCFA.');

        $this->assertCount(0, $this->pushes());
    }

    // --- Nouveaux événements côté pharmacie

    public function test_new_search_rings_the_members_who_answer_requests(): void
    {
        $issuer = $this->pharmacy('OFF-0001');
        $near = $this->pharmacy('OFF-0002', 5.36); // 1,1 km
        $assistant = $near->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['reply']])->refresh();
        $cashier = $near->users()->create(['name' => 'Ama', 'phone' => '0500000002', 'rights' => ['retrait']])->refresh();
        $code = SearchCode::create(['code' => 'K7P 42Q', 'pharmacy_id' => $issuer->id, 'channel' => 'comptoir', 'issued_at' => now(), 'expires_at' => now()->addDay()]);

        $this->as($this->client)->post('/api/v1/client/searches', ['code' => $code->code, 'mode' => 'liste', 'products' => [['n' => 'Coartem']], 'lat' => 5.35, 'lng' => -4.0, 'zone_label' => 'Ma position'])->assertCreated();
        $this->assertSame(0, $issuer->dispatches()->count());

        $dispatch = $near->dispatches()->sole();
        foreach ([$near->titulaireAccount()->sole(), $assistant] as $member) {
            $notification = $member->notifications()->sole();
            $this->assertSame('request.new', $notification->type);
            $this->assertSame(['title' => 'Nouvelle requête', 'body' => 'Un patient à 1,1 km attend votre réponse avant 10:30.', 'request' => $dispatch->id, 'search' => $dispatch->search->ref], $notification->data);
        }
        $this->assertSame(0, $cashier->notifications()->count());
        $this->assertSame(0, $issuer->titulaireAccount()->sole()->notifications()->count()); // celle qui a remis le code n'est pas sollicitée
    }

    public function test_new_reservation_asks_the_pharmacy_to_confirm(): void
    {
        $pharmacy = $this->pharmacy('OFF-0001');
        $code = SearchCode::create(['code' => 'K7P 42Q', 'pharmacy_id' => $pharmacy->id, 'channel' => 'comptoir', 'client_id' => $this->client->id, 'issued_at' => now(), 'expires_at' => now()->addDay(), 'used_at' => now()]);
        $search = $this->client->searches()->create(['ref' => 'RQ-1', 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [['n' => 'Amoxicilline', 'q' => 1]], 'lat' => 5.35, 'lng' => -4.0, 'radius_km' => 3, 'zone_label' => 'Ma position', 'cost' => 0, 'status' => 'answered', 'closes_at' => now()->addMinutes(30)]);
        $search->dispatches()->create(['pharmacy_id' => $pharmacy->id, 'distance_km' => 1, 'state' => 'answered']);
        $response = $search->responses()->create(['pharmacy_id' => $pharmacy->id, 'kind' => 'all', 'total' => 1500, 'answer_seconds' => 60, 'lines' => [['n' => 'Amoxicilline', 'q' => 1, 'available' => true, 'unit_price' => 1500, 'equivalent' => null]]]);
        $member = $pharmacy->titulaireAccount()->sole();
        $this->device($member, 'tok-pro');

        $this->as($this->client)->postJson('/api/v1/client/searches/RQ-1/reservations', ['response_id' => $response->id, 'method' => 'wallet'])->assertCreated();

        $push = $this->pushes()->sole();
        $this->assertSame(['type' => 'reservation.new', 'notification_id' => $member->notifications()->sole()->id, 'reservation' => (string) $search->reservations()->sole()->id], $push['data']);
        $this->assertSame('Un patient a réservé ses produits. Confirmez-la au plus vite : elle expire à 14:00.', $push['notification']['body']);
    }

    // --- Outils

    /** FCM : jeton OAuth, puis chaque envoi selon le jeton d'appareil. */
    private function fakeFirebase(): void
    {
        $key = openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => OPENSSL_KEYTYPE_RSA]);
        openssl_pkey_export($key, $pem);
        config(['rapidpharma.push' => ['driver' => 'fcm', 'firebase_credentials' => json_encode([
            'project_id' => 'rapidpharma-test', 'client_email' => 'push@rapidpharma-test.iam.gserviceaccount.com', 'private_key' => $pem,
        ])]]);
        $this->app->forgetInstance(PushSender::class);

        Http::fake([
            'oauth2.googleapis.com/*' => Http::response(['access_token' => 'oauth-token', 'expires_in' => 3600]),
            'fcm.googleapis.com/*' => function (Request $request) {
                $token = $request['message']['token'];

                return match (true) {
                    in_array($token, $this->unregistered, true) => Http::response(['error' => ['code' => 404, 'status' => 'NOT_FOUND', 'details' => [['errorCode' => 'UNREGISTERED']]]], 404),
                    in_array($token, $this->failing, true) => Http::response(['error' => ['code' => 503, 'status' => 'UNAVAILABLE', 'message' => 'Indisponible']], 503),
                    default => Http::response(['name' => 'projects/rapidpharma-test/messages/1']),
                };
            },
        ]);
    }

    /** Messages envoyés à FCM, dans l'ordre. */
    private function pushes(): Collection
    {
        return collect(Http::recorded())->map(fn (array $pair) => $pair[0])
            ->filter(fn (Request $request) => $request->url() === self::FCM)
            ->map(fn (Request $request) => $request['message'])->values();
    }

    private function register(Client $client, string $token, string $platform = 'android'): TestResponse
    {
        return $this->as($client)->putJson('/api/v1/client/devices', ['token' => $token, 'platform' => $platform]);
    }

    private function device(Client|PharmacyUser $account, string $token, string $platform = 'android'): PushDevice
    {
        return $account->pushDevices()->create(['token' => $token, 'platform' => $platform]);
    }

    private function pharmacy(string $code, float $lat = 5.35): Pharmacy
    {
        $pharmacy = Pharmacy::create(['code' => $code, 'name' => $code, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active', 'lat' => $lat, 'lng' => -4.0])->refresh();
        $pharmacy->users()->create(['name' => "Dr {$code}", 'phone' => '01000'.substr($code, -4).'0', 'role' => 'titulaire', 'rights' => []]);

        return $pharmacy;
    }

    private function as(Client|PharmacyUser $account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($account->createToken('mobile')->plainTextToken);
    }
}
