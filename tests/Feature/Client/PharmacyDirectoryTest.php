<?php

namespace Tests\Feature\Client;

use App\Models\Client;
use App\Models\GardePlanning;
use App\Models\Organisme;
use App\Models\Pharmacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class PharmacyDirectoryTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/client/pharmacies';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00'); // mardi
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        Sanctum::actingAs($this->client);
    }

    public function test_pharmacies_are_sorted_by_distance_or_by_name(): void
    {
        $this->pharmacy('OFF-3', 'Alpha', 5.40);
        $this->pharmacy('OFF-1', 'Zeta', 5.35);
        $this->pharmacy('OFF-2', 'Beta', null);
        $this->pharmacy('OFF-4', 'Suspendue', 5.34, ['status' => 'suspended']);

        $this->getJson(self::URL)->assertOk()->assertJsonPath('data.*.name', ['Alpha', 'Beta', 'Zeta'])->assertJsonPath('data.0.distance_km', null);
        $this->getJson(self::URL.'?lat=5.34&lng=-4')->assertJsonPath('data.*.name', ['Zeta', 'Alpha', 'Beta'])->assertJsonPath('data.0.distance_km', 1.1);
        $this->getJson(self::URL.'?lat=5.34&lng=-4&radius_km=3')->assertJsonPath('data.*.name', ['Zeta']);
        $this->getJson(self::URL.'?lat=5.34&lng=-4&per_page=1&page=2')->assertJsonPath('data.*.name', ['Alpha'])->assertJsonPath('meta.total', 3);
        $this->getJson(self::URL.'?lat=48&lng=2')->assertJsonValidationErrors(['lat', 'lng']);
        $this->getJson(self::URL.'?radius_km=3')->assertJsonValidationErrors('lat');
        $this->getJson(self::URL.'/OFF-4')->assertNotFound();
    }

    public function test_search_by_words(): void
    {
        $this->pharmacy('OFF-1', 'Pharmacie Saint-Joseph', 5.35, ['quartier' => 'Selmer', 'commune' => 'Yopougon']);
        $this->pharmacy('OFF-2', 'Pharmacie du Plateau', 5.35, ['commune' => 'Plateau']);
        $this->getJson(self::URL.'?q='.urlencode('yopougon, selmer'))->assertJsonPath('data.*.code', ['OFF-1']);
        $this->getJson(self::URL.'?q=%25')->assertJsonCount(0, 'data');
    }

    public function test_only_published_current_shifts_count_as_garde(): void
    {
        $current = ['starts_at' => '2026-12-05 08:00', 'ends_at' => '2026-12-12 08:00'];
        $december = GardePlanning::create(['month' => '2026-12', 'status' => 'draft']);
        $december->shifts()->create($current + ['pharmacy_id' => $this->pharmacy('OFF-1', 'A', 5.35)->id]);
        $december->shifts()->create(['pharmacy_id' => $this->pharmacy('OFF-2', 'B', 5.35)->id, 'starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-19 08:00']);
        $this->getJson(self::URL.'?garde=1')->assertJsonCount(0, 'data')->assertJsonPath('garde_planning', ['month' => '2026-12', 'published_at' => null]);

        $december->update(['status' => 'published', 'published_at' => '2026-11-30 09:00']);
        $this->getJson(self::URL.'?garde=1')->assertJsonPath('data.*.code', ['OFF-1'])->assertJsonPath('data.0.garde_until', '2026-12-12T08:00:00+00:00')->assertJsonPath('data.0.opening.is_open', true)->assertJsonPath('garde_planning.published_at', '2026-11-30T09:00:00+00:00');
        $this->getJson(self::URL)->assertJsonPath('data.1.garde_until', null);
        $this->travelTo('2026-12-12 08:00:00');
        $this->getJson(self::URL.'?garde=1')->assertJsonPath('data.*.code', ['OFF-2']);
    }

    public function test_opening_follows_the_hours(): void
    {
        $day = ['open' => '07:30', 'close' => '20:00'];
        $this->pharmacy('OFF-1', 'A', 5.35, ['hours' => ['lun' => $day, 'mar' => $day, 'mer' => $day, 'jeu' => $day, 'ven' => $day, 'sam' => ['open' => '07:30', 'close' => '13:00'], 'dim' => null]]);
        $this->pharmacy('OFF-2', 'B', 5.35);
        $opening = fn (string $at) => array_values([$this->travelTo($at), $this->getJson(self::URL.'/OFF-1')->assertOk()->json('data.opening')][1]);

        $this->assertSame([true, '2026-12-08T20:00:00+00:00', null], $opening('2026-12-08 07:30:00'));
        $this->assertSame([false, null, '2026-12-08T07:30:00+00:00'], $opening('2026-12-08 06:00:00'));
        $this->assertSame([false, null, '2026-12-09T07:30:00+00:00'], $opening('2026-12-08 20:00:00'));
        $this->assertSame([false, null, '2026-12-14T07:30:00+00:00'], $opening('2026-12-12 15:00:00')); // samedi après-midi → lundi
        $this->getJson(self::URL.'/OFF-2')->assertJsonPath('data.opening.is_open', null)->assertJsonPath('data.hours', null);
        $this->assertSame(Pharmacy::DAYS, array_keys($this->getJson(self::URL.'/OFF-1')->json('data.hours')));
    }

    public function test_insurance_filter_and_details(): void
    {
        [$mci, $nsia, $rejected] = array_map(fn (array $o) => Organisme::create($o + ['type' => 'assurance']), [['name' => 'MCI'], ['name' => 'NSIA'], ['name' => 'FAUX', 'status' => 'rejected']]);
        $this->pharmacy('OFF-1', 'A', 5.35, ['services' => ['tension', 'conseil'], 'titulaire_ordre' => 'SECRET'])->organismes()->attach([$mci->id, $nsia->id, $rejected->id]);
        $this->pharmacy('OFF-2', 'B', 5.35);
        $this->client->organismes()->attach($mci);

        $this->getJson(self::URL."?organismes[]={$mci->id}")->assertJsonPath('data.*.code', ['OFF-1'])->assertJsonPath('data.0.accepts_mine', ['MCI'])->assertJsonMissingPath('data.0.hours');
        $this->getJson(self::URL."?organismes[]={$rejected->id}")->assertJsonCount(0, 'data');
        $detail = $this->getJson(self::URL.'/OFF-1?lat=5.34&lng=-4')->assertJsonPath('data.organismes', ['MCI', 'NSIA'])->assertJsonPath('data.services', ['Tension artérielle', 'Conseil'])->assertJsonPath('data.distance_km', 1.1);
        $this->assertStringNotContainsString('SECRET', $detail->getContent());
    }

    private function pharmacy(string $code, string $name, ?float $lat, array $data = []): Pharmacy
    {
        return Pharmacy::create($data + ['code' => $code, 'name' => $name, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active', 'lat' => $lat, 'lng' => $lat === null ? null : -4.0]);
    }
}
