<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\SearchCode;
use App\Models\Ticket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Tableau de bord, pharmacies validées et planning des gardes du back office. */
class BackOfficeTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin';

    private Pharmacy $pharmacy;

    private PharmacyUser $titulaire;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 15:30:00'); // un mardi
        $this->pharmacy = $this->pharmacy('OFF-0001', 'Pharmacie Riviera');
        $this->titulaire = $this->pharmacy->users()->create(['name' => 'Dr Koné', 'phone' => '0700000001', 'role' => 'titulaire', 'rights' => []])->refresh();
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0500000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $this->admin('super');
    }

    public function test_dashboard_gives_figures_and_only_the_alerts_of_the_role(): void
    {
        $this->pharmacy('OFF-0002', 'Dossier', 'pending');
        $this->search('no_answer', answered: false);
        $this->search('answered', answered: true);
        Ticket::create(['ref' => 'TK-1', 'origin' => 'client', 'requester_id' => $this->client->id, 'category' => 'autre', 'subject' => 'Aide', 'status' => 'new', 'priority' => 'normale']);

        $data = $this->getJson(self::URL.'/dashboard')->assertOk()->json('data');
        $this->assertSame(['searches_today' => 2, 'answer_rate_7d' => 50, 'reservations_today' => 0, 'active_pharmacies' => 1, 'clients' => 1], $data['figures']);
        $this->assertSame(['applications' => 1, 'garde' => 0, 'tickets' => 1, 'contact_messages' => 0, 'organismes' => 0, 'boxes' => 0, 'cabinet' => 0, 'articles' => 0, 'searches' => 1, 'pharmacies' => 0], collect($data['alerts'])->pluck('count', 'key')->all());
        $this->assertSame('Aya Kouassi', $data['latest_searches'][0]['client']);

        $this->admin('fin');
        $data = $this->getJson(self::URL.'/dashboard')->assertOk()->json('data');
        $this->assertSame([], $data['alerts']);
        $this->assertNull($data['latest_searches']);
    }

    public function test_pharmacies_are_listed_without_applications_and_searched(): void
    {
        $this->pharmacy('OFF-0002', 'Pharmacie Plateau', 'suspended');
        $this->pharmacy('OFF-0003', 'Dossier en cours', 'pending');

        $this->getJson(self::URL.'/pharmacies')->assertOk()->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.code', 'OFF-0002')->assertJsonMissingPath('data.0.team')
            ->assertJsonPath('counts', ['active' => 1, 'inactive' => 0, 'suspended' => 1, 'removed' => 0, 'stale' => 0]);
        $this->getJson(self::URL.'/pharmacies?status=active')->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'OFF-0001');
        $this->getJson(self::URL.'/pharmacies?q=plateau')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/pharmacies/OFF-0003')->assertNotFound();
    }

    public function test_detail_gives_team_and_figures_of_the_last_30_days(): void
    {
        $this->search('answered', answered: true, seconds: 120);
        $this->search('no_answer', answered: false);

        $this->getJson(self::URL.'/pharmacies/OFF-0001')->assertOk()
            ->assertJsonPath('data.team.0.name', 'Dr Koné')
            ->assertJsonPath('stats', ['period_days' => 30, 'inactive_after' => 5, 'codes' => 2, 'codes_prev' => 0, 'median_answer_seconds' => 120, 'requests' => 2, 'responses' => 1, 'answer_rate' => 50, 'avg_answer_seconds' => 120, 'reservations_picked' => 0, 'rating' => null, 'reviews' => 0]);
    }

    public function test_team_activity_is_listed_newest_first(): void
    {
        $this->titulaire->log('Requête traitée', 'web', 'RQ-1');
        $this->travel(1)->minutes();
        $this->titulaire->log('Réservation confirmée', 'mobile', 'RS-2');

        $this->getJson(self::URL.'/pharmacies/OFF-0001/activity')->assertOk()
            ->assertJsonPath('data.0.action', 'Réservation confirmée')->assertJsonPath('data.0.member', 'Dr Koné')->assertJsonPath('meta.total', 2);
        $this->getJson(self::URL.'/pharmacies/OFF-0001/activity?q=RQ-1')->assertJsonCount(1, 'data');
    }

    public function test_suspension_needs_a_reason_and_is_told_to_the_pharmacy(): void
    {
        $this->postJson(self::URL.'/pharmacies/OFF-0001/status', ['status' => 'suspended'])->assertUnprocessable()->assertJsonValidationErrors('reason');
        $this->postJson(self::URL.'/pharmacies/OFF-0001/status', ['status' => 'suspended', 'reason' => 'Requêtes sans réponse'])->assertOk()
            ->assertJsonPath('data.status', 'suspended')->assertJsonPath('data.available', false)->assertJsonPath('data.review_note', 'Requêtes sans réponse');
        $this->assertSame('Pharmacie suspendue', $this->titulaire->notifications()->first()->data['title']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Pharmacie suspendue', 'target' => 'OFF-0001']);
        $this->postJson(self::URL.'/pharmacies/OFF-0001/status', ['status' => 'suspended', 'reason' => 'x'])->assertConflict()->assertJsonPath('error', 'same_status');

        $this->pharmacy->update(['unanswered_streak' => 4]);
        $this->postJson(self::URL.'/pharmacies/OFF-0001/status', ['status' => 'active'])->assertOk()->assertJsonPath('data.unanswered_streak', 0)->assertJsonPath('data.review_note', null);
    }

    public function test_removed_pharmacy_loses_its_future_gardes_and_stays_removed(): void
    {
        $this->putJson(self::URL.'/garde/2027-01', ['weeks' => ['2027-01-02' => ['OFF-0001']]])->assertOk();
        $this->postJson(self::URL.'/pharmacies/OFF-0001/status', ['status' => 'removed', 'reason' => 'Fermeture'])->assertOk();
        $this->assertSame(0, $this->pharmacy->gardeShifts()->count());
        $this->postJson(self::URL.'/pharmacies/OFF-0001/status', ['status' => 'active'])->assertConflict()->assertJsonPath('error', 'pharmacy_removed');
    }

    public function test_reading_roles_cannot_change_a_pharmacy_or_the_planning(): void
    {
        $this->admin('lecture');
        $this->getJson(self::URL.'/pharmacies/OFF-0001')->assertOk();
        $this->getJson(self::URL.'/garde/2027-01')->assertOk();
        $this->postJson(self::URL.'/pharmacies/OFF-0001/status', ['status' => 'suspended', 'reason' => 'x'])->assertForbidden();
        $this->putJson(self::URL.'/garde/2027-01', ['weeks' => ['2027-01-02' => []]])->assertForbidden();
        $this->admin('support');
        $this->getJson(self::URL.'/pharmacies')->assertForbidden();
    }

    public function test_month_is_cut_into_saturday_weeks_from_8_to_8(): void
    {
        $weeks = $this->getJson(self::URL.'/garde/2027-01')->assertOk()->assertJsonPath('data.status', null)->json('data.weeks');

        $this->assertSame(['2027-01-02', '2027-01-09', '2027-01-16', '2027-01-23', '2027-01-30'], array_map(fn ($w) => substr($w['starts_at'], 0, 10), $weeks));
        $this->assertSame(['2027-01-02T08:00:00+00:00', '2027-01-09T08:00:00+00:00'], [$weeks[0]['starts_at'], $weeks[0]['ends_at']]);
        $this->assertCount(4, $this->getJson(self::URL.'/garde/2026-12')->json('data.weeks'));
        $this->getJson(self::URL.'/garde/2027-13')->assertNotFound();
    }

    public function test_draft_is_saved_then_published_and_pharmacies_are_told(): void
    {
        $this->pharmacy('OFF-0002', 'Pharmacie du Plateau');
        $this->putJson(self::URL.'/garde/2027-01', ['weeks' => ['2027-01-02' => ['OFF-0001', 'OFF-0002'], '2027-01-09' => ['OFF-0002']]])->assertOk()
            ->assertJsonPath('data.status', 'draft')
            ->assertJsonPath('data.weeks.0.pharmacies.1', ['code' => 'OFF-0002', 'name' => 'Pharmacie du Plateau', 'commune' => 'Cocody', 'quartier' => null, 'phone' => null, 'status' => 'active', 'stale' => false]);
        $this->assertSame(0, $this->titulaire->notifications()->count());

        // Le brouillon n'est pas visible par la pharmacie.
        $this->travelTo('2027-01-03 10:00:00');
        $this->assertNull($this->pharmacy->currentGarde()->first());

        $this->putJson(self::URL.'/garde/2027-01', ['weeks' => ['2027-01-02' => ['OFF-0001']]])->assertOk()->assertJsonCount(1, 'data.weeks.0.pharmacies');
        $this->postJson(self::URL.'/garde/2027-01/publish')->assertOk()->assertJsonPath('data.status', 'published');
        $this->assertNotNull($this->pharmacy->currentGarde()->first());
        $this->assertSame('Votre pharmacie est de garde la semaine du samedi 2 janvier, de 8 h à 8 h.', $this->titulaire->notifications()->first()->data['body']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'Garde publiée', 'target' => '2027-01']);
        $this->postJson(self::URL.'/garde/2027-01/publish')->assertConflict();
    }

    public function test_published_planning_keeps_started_weeks(): void
    {
        $this->putJson(self::URL.'/garde/2026-12', ['weeks' => ['2026-12-05' => ['OFF-0001'], '2026-12-12' => []]])->assertOk();
        $this->postJson(self::URL.'/garde/2026-12/publish')->assertOk();

        $this->putJson(self::URL.'/garde/2026-12', ['weeks' => ['2026-12-05' => []]])->assertConflict()->assertJsonPath('error', 'week_started');
        // Renvoyer une semaine commencée sans la changer est accepté ; une pharmacie ajoutée ensuite est prévenue.
        $this->putJson(self::URL.'/garde/2026-12', ['weeks' => ['2026-12-05' => ['OFF-0001'], '2026-12-19' => ['OFF-0001']]])->assertOk()
            ->assertJsonPath('data.weeks.2.pharmacies.0.code', 'OFF-0001');
        $this->assertSame(2, $this->titulaire->notifications()->count());

        // Une semaine à venir retirée d'un planning publié : la pharmacie est prévenue.
        $this->putJson(self::URL.'/garde/2026-12', ['weeks' => ['2026-12-19' => []]])->assertOk();
        $removed = $this->titulaire->notifications()->where('type', 'garde.removed')->sole();
        $this->assertSame(['Garde annulée', "Votre pharmacie n'est plus de garde la semaine du samedi 19 décembre."], [$removed->data['title'], $removed->data['body']]);
    }

    public function test_only_saturdays_of_the_month_and_active_pharmacies_are_accepted(): void
    {
        $this->pharmacy('OFF-0002', 'Suspendue', 'suspended');
        $this->putJson(self::URL.'/garde/2027-01', ['weeks' => ['2027-01-03' => ['OFF-0001']]])->assertUnprocessable()->assertJsonPath('error', 'week_unknown');
        $this->putJson(self::URL.'/garde/2027-01', ['weeks' => ['2027-01-02' => ['OFF-0002', 'OFF-9999']]])->assertUnprocessable()
            ->assertJsonPath('error', 'pharmacy_not_active')->assertJsonPath('pharmacies', ['OFF-0002', 'OFF-9999']);
        $this->postJson(self::URL.'/garde/2027-02/publish')->assertUnprocessable()->assertJsonPath('error', 'planning_empty');
    }

    private function admin(string $role): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(Admin::create(['name' => $role, 'email' => "{$role}@example.test", 'role' => $role, 'status' => 'active'])->refresh());
    }

    private function pharmacy(string $code, string $name, string $status = 'active'): Pharmacy
    {
        return Pharmacy::create(['code' => $code, 'name' => $name, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => $status])->refresh();
    }

    private int $n = 0;

    private function search(string $status, bool $answered, int $seconds = 60): void
    {
        $n = ++$this->n;
        $code = SearchCode::create(['code' => "C{$n}", 'pharmacy_id' => $this->pharmacy->id, 'channel' => 'comptoir', 'client_id' => $this->client->id, 'issued_at' => now(), 'expires_at' => now()->addDay()]);
        $search = $this->client->searches()->create(['ref' => "RQ-{$n}", 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [], 'lat' => 5.3, 'lng' => -4, 'status' => $status, 'closes_at' => now()->addHour()]);
        $search->dispatches()->create(['pharmacy_id' => $this->pharmacy->id, 'distance_km' => 1, 'state' => $answered ? 'answered' : 'new']);
        if ($answered) {
            $search->responses()->create(['pharmacy_id' => $this->pharmacy->id, 'kind' => 'all', 'answer_seconds' => $seconds, 'lines' => []]);
        }
    }
}
