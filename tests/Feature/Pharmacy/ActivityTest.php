<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\SearchCode;
use App\Models\SearchDispatch;
use App\Models\SearchResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Écrans « Accueil » et « Activité » de la pharmacie. */
class ActivityTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pharmacy';

    private Pharmacy $pharmacy;

    private PharmacyUser $titulaire;

    private Client $client;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 15:30:00');
        $this->pharmacy = $this->pharmacy('OFF-0001');
        $this->titulaire = $this->pharmacy->users()->create(['name' => 'Dr', 'phone' => '0700000001', 'role' => 'titulaire', 'rights' => []])->refresh();
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0500000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();

        // Aujourd'hui : 3 requêtes, 2 réponses, 2 codes, 3 réservations dont 2 rapportent des frais.
        $this->request('2026-12-08 09:10', ['kind' => 'all', 'answer_seconds' => 60], 'picked');
        $this->request('2026-12-08 09:50', ['kind' => 'partial', 'answer_seconds' => 120], 'expired');
        $this->request('2026-12-08 14:00');
        $this->code('2026-12-08 08:00');
        $this->code('2026-12-08 12:00');
        $this->reservation($this->request('2026-12-01 10:00', ['kind' => 'all', 'answer_seconds' => 30]), 'refused', '2026-12-08 11:00');
        // Hier avant 15 h 30 : 1 requête, 1 code ; hier soir, hors comparaison.
        $this->request('2026-12-07 10:00');
        $this->request('2026-12-07 20:00');
        $this->code('2026-12-07 09:00');
        // Il y a 10 jours, et une autre pharmacie.
        $this->request('2026-11-28 10:00');
        $this->request('2026-12-08 10:00', pharmacy: $this->pharmacy('OFF-0002'));
    }

    public function test_day_figures_compare_with_yesterday_at_the_same_time(): void
    {
        $data = $this->as($this->titulaire)->getJson(self::URL.'/activity?period=day')->assertOk()->json('data');

        $this->assertSame(['period' => 'day', 'from' => '2026-12-08T00:00:00+00:00', 'to' => '2026-12-08T15:30:00+00:00'], array_intersect_key($data, array_flip(['period', 'from', 'to'])));
        $this->assertSame(['codes' => 2, 'requests' => 3, 'responses' => 2, 'responses_all' => 1, 'response_rate' => 67, 'answer_seconds' => 90, 'reservations' => 3, 'pickups' => 1, 'fees' => 120], $data['figures']);
        $this->assertSame(['codes' => 100, 'requests' => 200, 'responses' => null, 'responses_all' => null, 'response_rate' => null, 'answer_seconds' => null, 'reservations' => null, 'pickups' => null, 'fees' => null], $data['changes']);
        $this->assertCount(12, $data['chart']);
        // Le survol d'une barre détaille les réponses, le délai et les codes de la tranche.
        $this->assertSame(['label' => '8h', 'from' => '2026-12-08T08:00:00+00:00', 'value' => 2, 'answered' => 2, 'all' => 1, 'partial' => 1, 'none' => 0, 'answer_seconds' => 90, 'codes' => 1], $data['chart'][4]);
        $this->assertSame(3, array_sum(array_column($data['chart'], 'value')));
    }

    public function test_week_and_month_chart_one_bar_per_day(): void
    {
        $week = $this->as($this->titulaire)->getJson(self::URL.'/activity')->assertOk()->json('data');
        $this->assertSame('week', $week['period']);
        $this->assertSame(5, $week['figures']['requests']);
        $this->assertSame(['2026-12-02', '2026-12-08'], [$week['chart'][0]['label'], $week['chart'][6]['label']]);
        $this->assertSame([2, 3], [$week['chart'][5]['value'], $week['chart'][6]['value']]);
        $this->assertSame(150, $week['changes']['requests']); // 2 la semaine d'avant : 28 novembre et 1er décembre

        $month = $this->getJson(self::URL.'/activity?period=month')->json('data');
        $this->assertCount(30, $month['chart']);
        $this->assertSame(7, $month['figures']['requests']);
        $this->assertNull($month['changes']['requests']);

        $this->getJson(self::URL.'/activity?period=year')->assertUnprocessable();
    }

    public function test_dashboard_follows_the_member_rights(): void
    {
        $this->pharmacy->conversations()->create(['client_id' => $this->client->id, 'unread_pharmacy' => 2]);
        $this->as($this->titulaire)->getJson(self::URL.'/dashboard')->assertOk()
            ->assertJsonPath('data.today', ['codes' => 2, 'requests' => 3, 'answer_seconds' => 90])
            ->assertJsonPath('data.requests', 4) // requêtes sans réponse
            ->assertJsonPath('data.reservations', ['to_confirm' => 0, 'to_pickup' => 0])
            ->assertJsonPath('data.conversations', ['open' => 1, 'unread' => 2])
            ->assertJsonPath('data.box', null);

        $awa = $this->pharmacy->users()->create(['name' => 'Awa', 'phone' => '0700000002', 'role' => 'assistant', 'rights' => ['home', 'reply']])->refresh();
        $this->as($awa)->getJson(self::URL.'/dashboard')->assertOk()
            ->assertJsonPath('data.requests', 4)->assertJsonPath('data.reservations', null)->assertJsonPath('data.conversations', null);
        $this->getJson(self::URL.'/activity')->assertForbidden()->assertJsonPath('error', 'right_missing');
    }

    public function test_activity_splits_the_figures_by_member(): void
    {
        $awa = $this->pharmacy->users()->create(['name' => 'Awa', 'phone' => '0700000002', 'role' => 'assistant', 'job_title' => 'Caissier', 'rights' => ['activity']])->refresh();
        SearchResponse::query()->where('pharmacy_id', $this->pharmacy->id)->orderBy('id')->limit(2)->get()->each(fn (SearchResponse $r, int $i) => $r->update(['pharmacy_user_id' => $i ? $awa->id : $this->titulaire->id]));
        SearchCode::where('pharmacy_id', $this->pharmacy->id)->update(['issued_by' => $awa->id]);
        $awa->log('Code remis au comptoir', 'web', 'K1');

        $members = collect($this->as($this->titulaire)->getJson(self::URL.'/activity?period=day')->assertOk()->json('data.members'))->keyBy('name');

        $this->assertSame(['Dr', 'Awa'], $members->keys()->all()); // le titulaire d'abord
        $this->assertSame(['job_title' => 'Caissier', 'codes' => 2, 'responses' => 1, 'answer_seconds' => 120], array_intersect_key($members['Awa'], array_flip(['codes', 'responses', 'answer_seconds', 'job_title'])));
        $this->assertSame(['codes' => 0, 'responses' => 1, 'answer_seconds' => 60], array_intersect_key($members['Dr'], array_flip(['codes', 'responses', 'answer_seconds'])));
        $this->assertSame('2026-12-08T15:30:00+00:00', $members['Awa']['last_action_at']);
    }

    public function test_journal_filters_by_member_and_category(): void
    {
        $awa = $this->pharmacy->users()->create(['name' => 'Awa', 'phone' => '0700000002', 'role' => 'assistant', 'rights' => []])->refresh();
        $this->titulaire->log('Code remis au comptoir', 'web', 'K1', 'K1 · au comptoir');
        $awa->log('Retrait validé', 'mobile', 'RB9 X07', 'RB9 X07 · encaissé 5 200 FCFA par Wave');
        $this->travel(1)->minutes();
        $awa->log('Prise en charge ajoutée', 'web', 'MCI');
        $this->pharmacy('OFF-0003')->users()->create(['name' => 'Autre', 'phone' => '0700000009', 'role' => 'titulaire', 'rights' => []])->log('Membre ajouté', 'web');

        $this->as($this->titulaire)->getJson(self::URL.'/activity/journal')->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonPath('data.0', ['id' => 3, 'action' => 'Prise en charge ajoutée', 'category' => 'agrements', 'target' => 'MCI', 'details' => null, 'device' => 'web', 'member' => ['id' => $awa->id, 'name' => 'Awa'], 'at' => '2026-12-08T15:31:00+00:00'])
            ->assertJsonPath('filters.retraits', 'Mises de côté');
        $this->getJson(self::URL.'/activity/journal?member='.$awa->id.'&category=retraits')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.details', 'RB9 X07 · encaissé 5 200 FCFA par Wave');
        $this->getJson(self::URL.'/activity/journal?category=connexion')->assertUnprocessable();

        $this->as($awa)->getJson(self::URL.'/activity/journal')->assertForbidden();
    }

    private function request(string $at, ?array $response = null, ?string $reservation = null, ?Pharmacy $pharmacy = null): SearchResponse|SearchDispatch
    {
        $pharmacy ??= $this->pharmacy;
        $n = ++$this->n;
        $code = SearchCode::create(['code' => "C{$n}", 'pharmacy_id' => $pharmacy->id, 'channel' => 'comptoir', 'client_id' => $this->client->id, 'issued_at' => '2026-01-01', 'expires_at' => '2026-01-02']);
        $search = $this->client->searches()->create(['ref' => "RQ-{$n}", 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [], 'lat' => 5.3, 'lng' => -4, 'closes_at' => '2099-01-01', 'created_at' => $at]);
        $dispatch = $search->dispatches()->create(['pharmacy_id' => $pharmacy->id, 'distance_km' => 1, 'created_at' => $at]);
        if (! $response) {
            return $dispatch;
        }
        $dispatch->update(['state' => 'answered']);
        $answer = $search->responses()->create($response + ['pharmacy_id' => $pharmacy->id, 'lines' => [], 'created_at' => $at]);
        if ($reservation) {
            $this->reservation($answer, $reservation, $at);
        }

        return $answer;
    }

    private function reservation(SearchResponse $response, string $status, string $at): void
    {
        $this->client->reservations()->create([
            'search_id' => $response->search_id, 'search_response_id' => $response->id, 'pharmacy_id' => $response->pharmacy_id, 'pickup_code' => 'P'.(++$this->n),
            'fee' => 100, 'fee_pharmacy' => 60, 'fee_platform' => 40, 'total_counter' => 0, 'paid_at' => $at, 'expires_at' => $at, 'status' => $status,
            'confirmed_at' => $status === 'refused' ? null : $at, 'picked_at' => $status === 'picked' ? $at : null,
        ]);
    }

    private function code(string $at): void
    {
        SearchCode::create(['code' => 'K'.(++$this->n), 'pharmacy_id' => $this->pharmacy->id, 'channel' => 'comptoir', 'issued_at' => $at, 'expires_at' => $at]);
    }

    private function pharmacy(string $code): Pharmacy
    {
        return Pharmacy::create(['code' => $code, 'name' => $code, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active'])->refresh();
    }

    private function as(PharmacyUser $member): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($member->createToken('web')->plainTextToken);
    }
}
