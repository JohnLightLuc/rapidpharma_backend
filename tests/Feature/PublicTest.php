<?php

namespace Tests\Feature;

use App\Models\CollectionBox;
use App\Models\GardePlanning;
use App\Models\Pharmacy;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Données publiques de la landing page, lues sans compte. */
class PublicTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/public';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00');
    }

    public function test_tarifs_regles_par_le_back_office(): void
    {
        $this->getJson(self::URL.'/pricing')->assertOk()
            ->assertJsonPath('data.search_price', 100)
            ->assertJsonPath('data.reservation', ['enabled' => true, 'fee' => 100, 'pharmacy_share' => 30, 'hold_hours' => 4])
            ->assertJsonPath('data.plans.*.key', ['mensuel', 'trimestriel', 'annuel'])
            ->assertJsonPath('data.plans.2.services.2', 'Rappels de médication');

        Setting::create(['key' => 'search_price', 'value' => 150]);
        Setting::create(['key' => 'plans', 'value' => ['annuel' => ['price' => 3500]]]);
        $this->getJson(self::URL.'/pricing')->assertJsonPath('data.search_price', 150)->assertJsonPath('data.plans.2.price', 3500)->assertJsonPath('data.plans.0.price', 500);
    }

    public function test_pharmacies_de_garde_en_ce_moment(): void
    {
        $planning = GardePlanning::create(['month' => '2026-12', 'status' => 'published', 'published_at' => '2026-11-30 09:00']);
        $shift = ['starts_at' => '2026-12-05 08:00', 'ends_at' => '2026-12-12 08:00'];
        $planning->shifts()->create($shift + ['pharmacy_id' => $this->pharmacy('OFF-1', 'Pharmacie Zeta', 5.40, 'Yopougon')->id]);
        $planning->shifts()->create($shift + ['pharmacy_id' => $this->pharmacy('OFF-2', 'Pharmacie Alpha', 5.35, 'Cocody')->id]);
        $planning->shifts()->create($shift + ['pharmacy_id' => $this->pharmacy('OFF-3', 'Suspendue', 5.34, 'Cocody', 'suspended')->id]);
        $planning->shifts()->create(['pharmacy_id' => $this->pharmacy('OFF-4', 'Plus tard', 5.34, 'Cocody')->id, 'starts_at' => '2026-12-12 08:00', 'ends_at' => '2026-12-19 08:00']);

        $this->getJson(self::URL.'/garde')->assertOk()
            ->assertJsonPath('data.*.name', ['Pharmacie Alpha', 'Pharmacie Zeta'])
            ->assertJsonPath('data.0.garde_until', '2026-12-12T08:00:00+00:00')
            ->assertJsonPath('data.0.distance_km', null)
            ->assertJsonPath('published_at', '2026-11-30T09:00:00+00:00')
            ->assertJsonMissingPath('data.0.code');
        $this->getJson(self::URL.'/garde?lat=5.40&lng=-4')->assertJsonPath('data.*.name', ['Pharmacie Zeta', 'Pharmacie Alpha'])->assertJsonPath('data.0.distance_km', 0);
        $this->getJson(self::URL.'/garde?q=yopougon')->assertJsonPath('data.*.name', ['Pharmacie Zeta']);
        $this->getJson(self::URL.'/garde?lat=48&lng=2')->assertJsonValidationErrors(['lat', 'lng']);
    }

    public function test_box_les_plus_proches_sans_qr_code(): void
    {
        $near = $this->pharmacy('OFF-1', 'Proche', 5.35, 'Cocody');
        $far = $this->pharmacy('OFF-2', 'Loin', 5.45, 'Abobo');
        $closed = $this->pharmacy('OFF-3', 'Fermée', 5.35, 'Cocody', 'suspended');
        $box = fn (Pharmacy $p, array $data = []) => CollectionBox::create($data + ['pharmacy_id' => $p->id, 'code' => 'BX-'.substr($p->code, -1), 'qr_payload' => 'QR-'.$p->code, 'capacity' => 40, 'fill' => 0, 'status' => 'active', 'description' => 'Box verte, à l\'entrée', 'installed_at' => now()]);
        $box($far, ['fill' => 40]);
        $box($near);
        $box($closed);
        $box($this->pharmacy('OFF-4', 'Inactive', 5.35, 'Cocody'), ['status' => 'inactive']);

        $this->getJson(self::URL.'/boxes?lat=5.35&lng=-4')->assertOk()
            ->assertJsonPath('data.*.pharmacy.name', ['Proche', 'Loin'])
            ->assertJsonPath('data.1.full', true)
            ->assertJsonMissingPath('data.0.qr')
            ->assertJsonMissingPath('data.0.qr_payload');
    }

    public function test_limite_d_appels_par_visiteur(): void
    {
        for ($i = 0; $i < 120; $i++) {
            $this->getJson(self::URL.'/pricing')->assertOk();
        }
        $this->getJson(self::URL.'/pricing')->assertTooManyRequests();
    }

    private function pharmacy(string $code, string $name, float $lat, string $commune, string $status = 'active'): Pharmacy
    {
        return Pharmacy::create(['code' => $code, 'name' => $name, 'commune' => $commune, 'ville' => 'Abidjan', 'titulaire' => 'Dr', 'status' => $status, 'lat' => $lat, 'lng' => -4.0])->refresh();
    }
}
