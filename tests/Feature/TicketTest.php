<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Search;
use App\Models\SearchCode;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Du premier message du demandeur à la clôture par l'équipe. */
class TicketTest extends TestCase
{
    use RefreshDatabase;

    private const ADMIN = '/api/v1/admin/tickets';

    private Client $client;

    private Pharmacy $pharmacy;

    private PharmacyUser $member;

    private Admin $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $this->pharmacy = Pharmacy::forceCreate(['id' => $this->client->id, 'code' => 'OFF-0141', 'name' => 'Saint-Joseph', 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'pending'])->refresh();
        $this->member = $this->pharmacy->users()->create(['name' => 'Dr Koffi', 'phone' => '0100000001', 'role' => 'titulaire', 'rights' => []])->refresh();
        $this->admin = $this->admin('Fanta');
    }

    public function test_patient_and_support_discuss_until_closure(): void
    {
        $ref = $this->open()->assertCreated()->assertJsonPath('data.status', 'new')->assertJsonPath('data.messages.0.from', 'me')->json('data.ref');
        $this->assertMatchesRegularExpression('/^TK-2612-\d{5}$/', $ref);

        $this->as($this->admin)->getJson(self::ADMIN)->assertOk()->assertJsonPath('counts', ['new' => 1, 'in_progress' => 0, 'unassigned' => 1, 'waiting' => 0])->assertJsonPath('data.0.requester.name', 'Aya Kouassi');
        $this->postJson(self::ADMIN."/{$ref}/take")->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.assignee.name', 'Fanta');
        $this->postJson(self::ADMIN."/{$ref}/messages", ['body' => 'Sans choix'])->assertJsonValidationErrors('internal');
        $this->postJson(self::ADMIN."/{$ref}/messages", ['body' => 'Note secrète', 'internal' => true])->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.first_response_at', null);
        $this->assertSame(0, $this->client->notifications()->count());
        $this->postJson(self::ADMIN."/{$ref}/messages", ['body' => 'Bonjour', 'internal' => false])->assertJsonPath('data.status', 'waiting')->assertJsonPath('data.messages.*.kind', ['requester', 'system', 'note', 'admin']);
        $this->getJson(self::ADMIN)->assertJsonPath('counts.waiting', 1)->assertJsonPath('by_status.waiting', 1)->assertJsonPath('by_status.active', 1)->assertJsonPath('first_response_minutes', 0);

        $seen = $this->as($this->client)->getJson("/api/v1/client/tickets/{$ref}")->assertOk()->assertJsonPath('data.messages.*.from', ['me', 'support']);
        $this->assertStringNotContainsString('secrète', $seen->getContent());
        $this->assertStringNotContainsString('Fanta', $seen->getContent());
        $this->postJson("/api/v1/client/tickets/{$ref}/messages", ['body' => 'Merci'])->assertJsonPath('data.status', 'in_progress');

        $this->as($this->admin)->postJson(self::ADMIN."/{$ref}/close", ['reason' => 'Autre'])->assertJsonValidationErrors('reason');
        $this->postJson(self::ADMIN."/{$ref}/close", ['reason' => 'Résolu', 'message' => 'Bonne journée'])->assertOk()->assertJsonPath('data.status', 'closed');
        $this->postJson(self::ADMIN."/{$ref}/messages", ['body' => 'x', 'internal' => true])->assertConflict()->assertJsonPath('error', 'ticket_closed');
        $this->getJson(self::ADMIN)->assertJsonCount(0, 'data');
        $this->getJson(self::ADMIN.'?status=closed')->assertJsonCount(1, 'data');
        $this->as($this->client)->postJson("/api/v1/client/tickets/{$ref}/messages", ['body' => 'Encore'])->assertConflict();
        $this->assertEqualsCanonicalizing(['ticket.reply', 'ticket.closed'], $this->client->notifications()->pluck('type')->all());

        $this->as($this->admin)->postJson(self::ADMIN."/{$ref}/reopen")->assertOk()->assertJsonPath('data.status', 'in_progress')->assertJsonPath('data.close_reason', null);
        $this->postJson(self::ADMIN."/{$ref}/reopen")->assertConflict()->assertJsonPath('error', 'ticket_open');
        $this->assertSame(['Ticket assigné', 'Ticket clôturé', 'Ticket rouvert'], AuditLog::orderBy('id')->pluck('action')->all());
    }

    public function test_pharmacy_shares_its_tickets_and_is_notified(): void
    {
        $colleague = $this->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0100000002', 'rights' => []])->refresh();
        $off = $this->pharmacy->users()->create(['name' => 'Off', 'phone' => '0100000003', 'rights' => [], 'active' => false]);
        $ref = $this->as($this->member)->postJson('/api/v1/pharmacy/tickets', ['category' => 'technique', 'subject' => 'Dossier', 'body' => 'Où en est-il ?'])->assertCreated()->json('data.ref');
        $this->as($this->admin)->postJson(self::ADMIN."/{$ref}/messages", ['body' => 'En cours', 'internal' => false])->assertOk()->assertJsonPath('data.requester.id', 'OFF-0141');

        $this->as($colleague)->getJson('/api/v1/pharmacy/tickets')->assertJsonPath('data.0.ref', $ref);
        $this->getJson('/api/v1/pharmacy/notifications')->assertOk()->assertJsonPath('unread_count', 1)->assertJsonPath('data.0.ticket', $ref);
        $this->postJson('/api/v1/pharmacy/notifications/read')->assertNoContent();
        $this->assertSame([0, 1, 0], [$colleague->unreadNotifications()->count(), $this->member->unreadNotifications()->count(), $off->notifications()->count()]);
    }

    public function test_requesters_only_reach_their_own_tickets(): void
    {
        // Même identifiant pour le patient et la pharmacie : l'origine doit les distinguer.
        $this->assertSame($this->client->id, $this->pharmacy->id);
        $ref = $this->open()->json('data.ref');
        $this->as($this->member)->getJson("/api/v1/pharmacy/tickets/{$ref}")->assertNotFound();
        $this->getJson('/api/v1/pharmacy/tickets')->assertJsonCount(0, 'data');
        $other = Client::create(['public_id' => 'RP-10002', 'phone' => '0700000002', 'nom' => 'B', 'prenoms' => 'B'])->refresh();
        $this->as($other)->postJson("/api/v1/client/tickets/{$ref}/messages", ['body' => 'x'])->assertNotFound();
        $this->getJson(self::ADMIN)->assertForbidden();
    }

    public function test_linked_element_must_belong_to_the_requester(): void
    {
        $this->search('RQ-1');
        $this->open(['linked_ref' => 'RQ-1'])->assertCreated()->assertJsonPath('data.linked_ref', 'RQ-1');
        $this->open(['linked_ref' => 'RQ-9'])->assertUnprocessable()->assertJsonPath('error', 'linked_ref_unknown');
        $this->open(['category' => 'recredit'])->assertUnprocessable()->assertJsonPath('error', 'search_required');
        $this->as($this->member)->postJson('/api/v1/pharmacy/tickets', ['category' => 'autre', 'subject' => 'x', 'body' => 'x', 'linked_ref' => 'RQ-1'])->assertUnprocessable();
        $this->as($this->client)->postJson('/api/v1/client/tickets', [])->assertJsonValidationErrors(['category', 'subject', 'body']);
    }

    public function test_recredit_is_given_once_when_every_answer_is_negative(): void
    {
        $search = $this->search('RQ-1', 'none');
        $ref = $this->open(['category' => 'recredit', 'linked_ref' => 'RQ-1'])->json('data.ref');
        $recredit = fn () => $this->as($this->admin)->postJson(self::ADMIN."/{$ref}/recredit");
        $recredit()->assertConflict()->assertJsonPath('message', 'Cette recherche est encore en cours.');
        $this->travel(31)->minutes();
        $recredit()->assertOk();
        $recredit()->assertConflict()->assertJsonPath('error', 'recredit_refused');
        $this->assertSame([100, 'recredited'], [$this->client->fresh()->wallet, $search->fresh()->status]);
        $this->assertDatabaseHas('wallet_transactions', ['type' => 'recredit', 'amount' => 100, 'reference' => 'RQ-1', 'admin_id' => $this->admin->id]);
        $this->assertDatabaseCount('wallet_transactions', 1);
    }

    public function test_recredit_is_refused_otherwise(): void
    {
        $this->search('RQ-1', 'partial');
        $this->search('RQ-2', 'none', ['cost' => 0]);
        $this->search('RQ-3', 'none', ['status' => 'stopped', 'ended_at' => now()]);
        $this->search('RQ-4'); // aucune réponse : recrédit automatique
        $refs = array_map(fn (int $i) => $this->open(['category' => 'recredit', 'linked_ref' => "RQ-{$i}"])->json('data.ref'), [1, 2, 3, 4]);
        $plain = $this->open()->json('data.ref');
        $this->travel(31)->minutes();
        $this->as($this->admin);
        foreach ($refs as $ref) {
            $this->postJson(self::ADMIN."/{$ref}/recredit")->assertConflict()->assertJsonPath('error', 'recredit_refused');
        }
        $this->postJson(self::ADMIN."/{$plain}/recredit")->assertUnprocessable();
        $this->assertSame(100, $this->client->fresh()->wallet);
    }

    public function test_assignment_filters_and_access(): void
    {
        $ref = $this->open()->json('data.ref');
        $awa = $this->admin('Awa');
        $finance = $this->admin('Fin', 'fin');
        $this->as($this->admin)->getJson(self::ADMIN.'/options')->assertOk()->assertJsonPath('data.assignees.*.name', ['Awa', 'Fanta']);
        $this->patchJson(self::ADMIN."/{$ref}", ['assigned_to' => $awa->id, 'priority' => 'haute'])->assertOk()->assertJsonPath('data.assignee.name', 'Awa')->assertJsonPath('data.priority', 'haute')->assertJsonPath('data.status', 'in_progress');
        $this->patchJson(self::ADMIN."/{$ref}", ['priority' => 'basse', 'assigned_to' => $finance->id])->assertUnprocessable()->assertJsonPath('error', 'not_assignable');
        $this->assertSame('haute', Ticket::sole()->priority);
        $this->getJson(self::ADMIN.'?mine=1')->assertJsonCount(0, 'data');
        $this->getJson(self::ADMIN.'?origin=pharmacy')->assertJsonCount(0, 'data');
        $this->getJson(self::ADMIN."?q={$ref}")->assertJsonCount(1, 'data');
        $this->patchJson(self::ADMIN."/{$ref}", ['assigned_to' => null, 'status' => 'solved'])->assertJsonPath('data.assignee', null)->assertJsonPath('data.status', 'solved');
        $this->patchJson(self::ADMIN."/{$ref}", ['status' => 'closed'])->assertJsonValidationErrors('status'); // la clôture exige un motif

        $this->as($this->admin('Lecture', 'lecture'))->getJson(self::ADMIN."/{$ref}")->assertOk();
        $this->postJson(self::ADMIN."/{$ref}/take")->assertForbidden();
        $this->as($finance)->getJson(self::ADMIN)->assertForbidden();
    }

    public function test_opening_is_limited_per_day(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->open()->assertCreated();
        }
        $this->open()->assertTooManyRequests();
    }

    // --- Outils

    private function as(Client|PharmacyUser|Admin $account): static
    {
        Sanctum::actingAs($account);

        return $this;
    }

    private function open(array $data = []): TestResponse
    {
        return $this->as($this->client)->postJson('/api/v1/client/tickets', $data + ['category' => 'autre', 'subject' => 'Question', 'body' => 'Bonjour']);
    }

    private function admin(string $name, string $role = 'support'): Admin
    {
        return Admin::create(['name' => $name, 'email' => strtolower($name).'@example.test', 'role' => $role, 'status' => 'active'])->refresh();
    }

    private function search(string $ref, ?string $answer = null, array $data = []): Search
    {
        $code = SearchCode::create(['code' => substr($ref, 3).'AA 111', 'pharmacy_id' => $this->pharmacy->id, 'channel' => 'comptoir', 'client_id' => $this->client->id, 'issued_at' => now(), 'expires_at' => now()->addDay()]);
        $search = $this->client->searches()->create($data + ['ref' => $ref, 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [['n' => 'A', 'q' => 1]], 'lat' => 5.39, 'lng' => -3.99, 'radius_km' => 3, 'zone_label' => 'x', 'cost' => 100, 'status' => $answer ? 'answered' : 'diffusing', 'closes_at' => now()->addMinutes(30)]);
        if ($answer) {
            $search->responses()->create(['pharmacy_id' => $this->pharmacy->id, 'kind' => $answer, 'total' => 0, 'answer_seconds' => 1, 'lines' => []]);
        }

        return $search;
    }
}
