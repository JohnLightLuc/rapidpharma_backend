<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\Search;
use App\Models\SearchCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Patients et recherches vus par le support. */
class ClientSearchTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin';

    private Admin $admin;

    private Client $client;

    private Pharmacy $pharmacy;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = $this->client('RP-10001', '0500000001', 'Aya');
        $this->pharmacy = Pharmacy::create(['code' => 'OFF-0001', 'name' => 'Pharmacie Riviera', 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active'])->refresh();
        $this->admin('support');
    }

    public function test_clients_are_searched_by_id_phone_or_name(): void
    {
        $this->client('RP-10002', '0700000002', 'Marc');
        $this->client('RP-10003', '0700000003', 'Awa')->update(['anonymized_at' => now(), 'phone' => 'deleted-3']);

        $this->getJson(self::URL.'/clients')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('data.0.name', 'Compte supprimé')->assertJsonPath('data.0.status', 'deleted');
        $this->getJson(self::URL.'/clients?q=05 00 00')->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', 'RP-10001');
        $this->getJson(self::URL.'/clients?q=marc')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/clients?status=active')->assertJsonCount(2, 'data');
    }

    public function test_detail_gives_wallet_history_searches_and_tickets_but_no_health_data(): void
    {
        $this->search('answered', 'none');

        $data = $this->getJson(self::URL.'/clients/RP-10001')->assertOk()->json('data');
        $this->assertSame('Aya Kouassi', $data['name']);
        $this->assertSame('RQ-1', $data['searches'][0]['ref']);
        $this->assertArrayNotHasKey('blood_group', $data);
        $this->getJson(self::URL.'/clients/RP-99999')->assertNotFound();
    }

    public function test_suspension_needs_a_reason_and_closes_sessions(): void
    {
        $this->client->createToken('mobile');
        $this->postJson(self::URL.'/clients/RP-10001/status', ['status' => 'suspended'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson(self::URL.'/clients/RP-10001/status', ['status' => 'suspended', 'reason' => 'Fraude'])->assertOk()->assertJsonPath('data.status', 'suspended');
        $this->assertSame(0, $this->client->tokens()->count());
        $this->assertDatabaseHas('audit_logs', ['action' => 'Patient suspendu', 'target' => 'RP-10001']);
        $this->postJson(self::URL.'/clients/RP-10001/status', ['status' => 'suspended', 'reason' => 'x'])->assertConflict();
        $this->postJson(self::URL.'/clients/RP-10001/status', ['status' => 'active'])->assertOk()->assertJsonPath('data.status', 'active');
    }

    public function test_goodwill_credit_is_traced_and_told_to_the_patient(): void
    {
        $this->postJson(self::URL.'/clients/RP-10001/credit', ['amount' => 50, 'reason' => 'Geste'])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->postJson(self::URL.'/clients/RP-10001/credit', ['amount' => 500, 'reason' => 'Geste commercial'])->assertOk()
            ->assertJsonPath('data.wallet', 500)->assertJsonPath('data.transactions.0.admin', 'support')->assertJsonPath('data.transactions.0.reference', 'Geste commercial');
        $this->assertSame('Porte-monnaie crédité', $this->client->notifications()->first()->data['title']);
        $this->getJson(self::URL.'/clients/RP-10001/transactions')->assertOk()->assertJsonPath('meta.total', 1);

        $this->client->update(['anonymized_at' => now()]);
        $this->postJson(self::URL.'/clients/RP-10001/credit', ['amount' => 500, 'reason' => 'x'])->assertConflict()->assertJsonPath('error', 'account_deleted');
    }

    public function test_searches_are_filtered_and_detailed_without_the_prescription(): void
    {
        $this->search('answered', 'partial');
        $this->search('diffusing');

        $this->getJson(self::URL.'/searches')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.0.ref', 'RQ-2');
        $this->getJson(self::URL.'/searches?status=answered')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/searches?q=RP-10001')->assertJsonCount(2, 'data');
        $this->getJson(self::URL.'/searches?pharmacy=OFF-0001&from=2026-12-08&to=2026-12-08')->assertJsonCount(2, 'data');
        $this->getJson(self::URL.'/searches?from=2026-12-09')->assertJsonCount(0, 'data');

        $this->getJson(self::URL.'/searches/RQ-1')->assertOk()
            ->assertJsonPath('data.issuer.code', 'OFF-0001')
            ->assertJsonPath('data.pharmacies.0.response.kind', 'partial')
            ->assertJsonPath('data.can_recredit', false)
            ->assertJsonMissingPath('data.media_path');
    }

    public function test_paid_search_with_only_negative_answers_can_be_recredited_once(): void
    {
        $search = $this->search('answered', 'none', ['cost' => 100, 'ended_at' => now()]);
        $this->getJson(self::URL.'/searches/RQ-1')->assertJsonPath('data.can_recredit', true);

        $this->postJson(self::URL.'/searches/RQ-1/recredit')->assertOk()->assertJsonPath('data.status', 'recredited');
        $this->assertSame(100, $this->client->fresh()->wallet);
        $this->assertDatabaseHas('wallet_transactions', ['type' => 'recredit', 'reference' => 'RQ-1', 'admin_id' => $this->admin->id]);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Recrédit recherche', 'target' => 'RQ-1']);
        $this->postJson(self::URL.'/searches/RQ-1/recredit')->assertConflict()->assertJsonPath('error', 'recredit_refused');
        $this->assertSame(100, $search->client->fresh()->wallet);
    }

    public function test_access_follows_the_role(): void
    {
        $this->search('answered', 'none', ['cost' => 100, 'ended_at' => now()]);
        $this->admin('ref'); // recherches en lecture, pas de patients
        $this->getJson(self::URL.'/searches/RQ-1')->assertOk();
        $this->postJson(self::URL.'/searches/RQ-1/recredit')->assertForbidden();
        $this->getJson(self::URL.'/clients')->assertForbidden();
        $this->admin('lecture');
        $this->getJson(self::URL.'/clients/RP-10001')->assertOk();
        $this->postJson(self::URL.'/clients/RP-10001/credit', ['amount' => 500, 'reason' => 'x'])->assertForbidden();
    }

    public function test_a_running_search_is_closed_by_the_support(): void
    {
        $this->client->update(['wallet' => 0]);
        $search = $this->search('diffusing', null, ['cost' => 100]);

        $this->postJson(self::URL.'/searches/RQ-1/close')->assertOk()->assertJsonPath('data.status', 'recredited');
        $this->assertNotNull($search->fresh()->ended_at);
        $this->assertSame(100, $this->client->fresh()->wallet);
        $this->postJson(self::URL.'/searches/RQ-1/close')->assertStatus(409)->assertJsonPath('error', 'search_ended');
        $this->assertDatabaseHas('audit_logs', ['action' => 'Recherche clôturée', 'target' => 'RQ-1']);
    }

    public function test_the_support_extends_or_cancels_a_subscription_with_a_reason(): void
    {
        $this->postJson(self::URL.'/clients/RP-10001/subscription', ['action' => 'extend', 'days' => 7, 'reason' => 'Geste'])->assertStatus(409)->assertJsonPath('error', 'no_subscription');
        $sub = $this->client->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-31']);

        $this->postJson(self::URL.'/clients/RP-10001/subscription', ['action' => 'extend', 'days' => 7])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson(self::URL.'/clients/RP-10001/subscription', ['action' => 'extend', 'days' => 7, 'reason' => 'Panne'])->assertOk()
            ->assertJsonPath('data.subscription.ends_at', '2027-01-07');
        $this->assertSame(1, $this->client->notifications()->count());

        $this->postJson(self::URL.'/clients/RP-10001/subscription', ['action' => 'cancel', 'reason' => 'Doublon'])->assertOk();
        $this->assertSame('cancelled', $sub->fresh()->status);
        $this->assertSame(['Abonnement prolongé', 'Abonnement résilié'], AuditLog::orderBy('id')->pluck('action')->all());
    }

    private function admin(string $role): void
    {
        $this->app['auth']->forgetGuards();
        $this->admin = Admin::create(['name' => $role, 'email' => "{$role}@example.test", 'role' => $role, 'status' => 'active'])->refresh();
        Sanctum::actingAs($this->admin);
    }

    private function client(string $id, string $phone, string $prenoms): Client
    {
        return Client::create(['public_id' => $id, 'phone' => $phone, 'nom' => 'Kouassi', 'prenoms' => $prenoms])->refresh();
    }

    private function search(string $status, ?string $kind = null, array $extra = []): Search
    {
        $n = ++$this->n;
        $code = SearchCode::create(['code' => "C{$n}", 'pharmacy_id' => $this->pharmacy->id, 'channel' => 'comptoir', 'client_id' => $this->client->id, 'issued_at' => now(), 'expires_at' => now()->addDay()]);
        $search = $this->client->searches()->create($extra + ['ref' => "RQ-{$n}", 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [['n' => 'Doliprane', 'q' => 1]], 'lat' => 5.3, 'lng' => -4, 'status' => $status, 'closes_at' => now()->addHour()]);
        $search->dispatches()->create(['pharmacy_id' => $this->pharmacy->id, 'distance_km' => 1, 'state' => $kind ? 'answered' : 'new']);
        if ($kind) {
            $search->responses()->create(['pharmacy_id' => $this->pharmacy->id, 'kind' => $kind, 'answer_seconds' => 60, 'lines' => []]);
        }

        return $search;
    }
}
