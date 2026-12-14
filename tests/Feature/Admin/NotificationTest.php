<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Services\AdminNotifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Cloche et profil de chaque administrateur. */
class NotificationTest extends TestCase
{
    use RefreshDatabase;

    private Admin $ref;

    private Admin $support;

    protected function setUp(): void
    {
        parent::setUp();
        $this->ref = Admin::create(['name' => 'Fanta', 'email' => 'ref@example.test', 'role' => 'ref', 'status' => 'active'])->refresh();
        $this->support = Admin::create(['name' => 'Yao', 'email' => 'support@example.test', 'role' => 'support', 'status' => 'active'])->refresh();
        Admin::create(['name' => 'Invité', 'email' => 'inv@example.test', 'role' => 'super', 'status' => 'invited']);
    }

    public function test_events_reach_the_admins_of_the_module_and_each_reads_his_own(): void
    {
        config(['rapidpharma.landing_key' => 'cle-landing']);
        Organisme::findOrDeclare('Mutuelle des enseignants', 'mutuelle', $this->support);
        Organisme::findOrDeclare('Mutuelle des enseignants', 'mutuelle', $this->support); // déjà connu : pas de nouvelle alerte
        $this->postJson('/api/v1/public/contact', ['name' => 'Awa', 'contact' => '0707070707', 'message' => 'Bonjour, une question sur vos tarifs.'], ['X-Landing-Key' => 'cle-landing'])->assertCreated();

        Sanctum::actingAs($this->ref);
        $this->getJson('/api/v1/admin/notifications')->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.category', 'orgs')->assertJsonPath('data.0.tab', 'off')->assertJsonPath('data.0.read', false)
            ->assertJsonPath('data.0.title', 'Organisme déclaré · MUTUELLE DES ENSEIGNANTS')
            ->assertJsonPath('counts', ['all' => 1, 'unread' => 1, 'off' => 1, 'sup' => 0, 'fin' => 0]);

        $this->app['auth']->forgetGuards();
        Sanctum::actingAs($this->support);
        $id = $this->getJson('/api/v1/admin/notifications?tab=sup')->assertJsonPath('data.0.category', 'recl')->assertJsonPath('data.0.link.screen', 'contact-messages')->json('data.0.id');
        $this->postJson("/api/v1/admin/notifications/{$id}/read")->assertOk()->assertJsonPath('data.read', true);
        $this->getJson('/api/v1/admin/notifications?tab=unread')->assertJsonCount(0, 'data');
        $this->getJson('/api/v1/admin/notifications?tab=bad')->assertJsonValidationErrors('tab');

        // La notification d'un autre administrateur reste introuvable.
        $other = $this->ref->notifications()->value('id');
        $this->postJson("/api/v1/admin/notifications/{$other}/read")->assertNotFound();
        $this->assertNull($this->ref->notifications()->value('read_at'));
    }

    public function test_preferences_silence_a_category_and_everything_is_marked_read(): void
    {
        Sanctum::actingAs($this->ref);
        $this->patchJson('/api/v1/admin/profile', ['notification_prefs' => ['kyc' => false]])->assertOk()
            ->assertJsonPath('data.notification_prefs', ['kyc' => false, 'recl' => true, 'garde' => true, 'pay' => false, 'digest' => true]);
        $this->patchJson('/api/v1/admin/profile', ['notification_prefs' => ['inconnu' => true]])->assertJsonValidationErrors('notification_prefs');

        $this->assertSame(0, app(AdminNotifier::class)->send('kyc', 'Nouvelle inscription', null, ['screen' => 'kyc']));
        $this->assertSame(1, app(AdminNotifier::class)->send('garde', 'Planning', null, ['screen' => 'garde']));
        $this->assertSame(1, app(AdminNotifier::class)->send('pharma', 'Officine sans réponse', null, ['screen' => 'pharmacies']));

        $this->postJson('/api/v1/admin/notifications/read')->assertOk()->assertJsonPath('data.marked', 2);
        $this->getJson('/api/v1/admin/notifications')->assertJsonPath('counts.unread', 0)->assertJsonPath('counts.all', 2);
    }

    public function test_a_pharmacy_reaching_the_alert_threshold_is_reported_once(): void
    {
        $pharmacy = Pharmacy::create(['code' => 'OFF-0001', 'name' => 'Pharmacie Azur', 'agrement' => 'A-1', 'commune' => 'Cocody', 'titulaire' => 'Dr K', 'status' => 'active', 'unanswered_streak' => 3]);
        Pharmacy::missedRequests([$pharmacy->id]);
        $this->assertSame(0, $this->ref->notifications()->count());
        Pharmacy::missedRequests([$pharmacy->id, $pharmacy->id]);
        Pharmacy::missedRequests([$pharmacy->id]);
        $this->assertSame(6, $pharmacy->fresh()->unanswered_streak); // seuil à 5 : une seule alerte
        $this->assertSame(['Officine sans réponse · Pharmacie Azur'], $this->ref->notifications()->get()->pluck('data.title')->all());
    }

    public function test_profile_edits_name_and_phone_but_not_the_email(): void
    {
        Sanctum::actingAs($this->support);
        $this->patchJson('/api/v1/admin/profile', ['name' => 'Yao Serge', 'phone' => '07 07 07 07 07', 'email' => 'autre@example.test'])->assertOk()
            ->assertJsonPath('data.name', 'Yao Serge')->assertJsonPath('data.phone', '0707070707')->assertJsonPath('data.email', 'support@example.test');
        $this->patchJson('/api/v1/admin/profile', ['phone' => '123'])->assertJsonValidationErrors('phone');
        $this->patchJson('/api/v1/admin/profile', ['phone' => null])->assertOk()->assertJsonPath('data.phone', null);
        $this->assertDatabaseHas('audit_logs', ['admin_id' => $this->support->id, 'action' => 'Profil modifié']);
    }

    public function test_sessions_show_the_device_and_other_ones_can_be_closed(): void
    {
        $login = function (string $agent) {
            $this->postJson('/api/v1/admin/auth/code', ['email' => 'support@example.test'])->assertOk();
            preg_match('/\b\d{6}\b/', collect(Mail::mailer('array')->getSymfonyTransport()->messages())->last()->getOriginalMessage()->getTextBody(), $code);
            $this->app['auth']->forgetGuards();

            return $this->postJson('/api/v1/admin/auth/verify', ['email' => 'support@example.test', 'code' => $code[0], 'client_ip' => '41.202.10.5', 'client_agent' => $agent])->assertOk()->json('data.token');
        };
        $laptop = $login('Mozilla/5.0 (Macintosh; Intel Mac OS X 14_5) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36');
        $this->travel(5)->minutes(); // un code par minute et par adresse
        $phone = $login('Mozilla/5.0 (iPhone; CPU iPhone OS 18_1 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/18.1 Mobile/15E148 Safari/604.1');

        $this->app['auth']->forgetGuards();
        $sessions = $this->withToken($laptop)->getJson('/api/v1/admin/profile')->assertOk()
            ->assertJsonCount(2, 'data.sessions')
            ->assertJsonPath('data.sessions.0.current', true)->assertJsonPath('data.sessions.0.device', ['label' => 'Chrome · macOS', 'kind' => 'laptop'])
            ->assertJsonPath('data.sessions.0.ip', '41.202.10.5')
            ->assertJsonPath('data.sessions.1.device', ['label' => 'Safari · iPhone', 'kind' => 'phone'])->json('data.sessions');

        $this->withToken($laptop)->deleteJson('/api/v1/admin/profile/sessions/'.$sessions[0]['id'])->assertUnprocessable();
        $this->withToken($laptop)->deleteJson('/api/v1/admin/profile/sessions/'.$sessions[1]['id'])->assertNoContent();
        $this->app['auth']->forgetGuards();
        $this->withToken($phone)->getJson('/api/v1/admin/me')->assertUnauthorized();
        $this->app['auth']->forgetGuards();
        $this->withToken($laptop)->deleteJson('/api/v1/admin/profile/sessions')->assertOk()->assertJsonPath('data.closed', 0);
    }
}
