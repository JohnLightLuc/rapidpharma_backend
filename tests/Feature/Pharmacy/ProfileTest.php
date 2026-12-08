<?php

namespace Tests\Feature\Pharmacy;

use App\Models\GardePlanning;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/pharmacy/profile';

    private Pharmacy $pharmacy;

    private PharmacyUser $member;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-08 10:00:00');
        $this->pharmacy = Pharmacy::create(['code' => 'OFF-0102', 'name' => 'Les Flamboyants', 'commune' => 'Cocody', 'titulaire' => 'Dr Koné', 'status' => 'active']);
        $this->member = $this->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0700000002', 'rights' => ['agr']])->refresh();
        $this->withToken($this->member->createToken('web')->plainTextToken);
    }

    public function test_hours_services_and_contacts_are_saved(): void
    {
        $hours = $this->hours();
        $this->send('PATCH', '', ['hours' => $hours, 'services' => ['pesee', 'tension']])->assertOk();
        $this->send('PATCH', '', ['phone' => '27 23 45 12 08', 'mobile' => '+2250758171619', 'email' => 'Contact@Example.test', 'landmark' => 'Face à la station', 'lat' => 5.339, 'lng' => -4.079, 'name' => 'Autre', 'status' => 'removed'])->assertOk();

        $data = $this->send('GET')->assertOk()->json('data');
        $this->assertSame($hours, $data['hours']);
        $this->assertSame(['tension', 'pesee'], array_column(array_filter($data['services'], fn ($s) => $s['active']), 'key'));
        $this->assertSame(['Les Flamboyants', 'active', '2723451208', '0758171619', 'contact@example.test', 5.339], [$data['name'], $data['status'], $data['phone'], $data['mobile'], $data['email'], $data['lat']]);
    }

    public function test_profile_fields_are_validated(): void
    {
        $bad = fn (array $days) => $this->send('PATCH', '', ['hours' => $days + $this->hours()]);
        $bad(['lun' => ['open' => '20:00', 'close' => '07:30']])->assertJsonValidationErrors('hours.lun.close');
        $bad(['lun' => ['open' => '7h', 'close' => '20:00']])->assertJsonValidationErrors('hours.lun.open');
        $bad(['lun' => ['open' => '07:30']])->assertJsonValidationErrors('hours.lun');
        $bad(['lun' => ['open' => null, 'close' => null]])->assertUnprocessable();
        $bad(['lundi' => null])->assertJsonValidationErrors('hours');
        $this->send('PATCH', '', ['hours' => ['lun' => null]])->assertJsonValidationErrors('hours');
        $this->send('PATCH', '', ['services' => ['coiffure'], 'phone' => '', 'lat' => 48.8])->assertJsonValidationErrors(['services.0', 'phone', 'lat', 'lng']);
        $this->assertNull($this->pharmacy->fresh()->hours);
    }

    public function test_profile_is_read_only_without_the_right(): void
    {
        $organisme = Organisme::create(['name' => 'MCI', 'type' => 'assurance']);
        $this->member->update(['rights' => []]);
        $this->send('GET')->assertOk();
        foreach ([['PATCH', ''], ['POST', '/organismes'], ['POST', '/organismes/confirm'], ['PUT', "/organismes/{$organisme->id}"], ['DELETE', "/organismes/{$organisme->id}"]] as [$method, $path]) {
            $this->send($method, $path)->assertForbidden()->assertJsonPath('right', 'agr');
        }
    }

    public function test_availability_can_be_changed_by_any_member(): void
    {
        $this->member->update(['rights' => []]);
        $url = '/api/v1/pharmacy/availability';
        $this->putJson($url, ['available' => false])->assertOk()->assertJsonPath('data.available', false);
        $this->app['auth']->forgetGuards();
        $this->putJson($url, ['available' => false])->assertOk();
        $this->assertFalse($this->pharmacy->fresh()->available);
        $this->assertSame(['Pharmacie indisponible'], $this->pharmacy->activities()->pluck('action')->all());
        $this->putJson($url, [])->assertJsonValidationErrors('available');
    }

    public function test_organismes_are_added_and_removed(): void
    {
        $mci = Organisme::create(['name' => 'MCI', 'type' => 'assurance']);
        $rejected = Organisme::create(['name' => 'X', 'type' => 'assurance', 'status' => 'rejected']);
        $this->send('PUT', "/organismes/{$mci->id}")->assertOk()->assertJsonPath('data.organismes.0.name', 'MCI')->assertJsonPath('data.organismes_updated_by', 'Yao');
        $this->send('PUT', "/organismes/{$mci->id}")->assertOk()->assertJsonCount(1, 'data.organismes');
        $this->send('PUT', "/organismes/{$rejected->id}")->assertNotFound();

        $this->send('POST', '/organismes', ['name' => ' mutuelle  élite', 'type' => 'mutuelle'])->assertCreated()->assertJsonPath('data.organismes.1.name', 'MUTUELLE ÉLITE')->assertJsonPath('data.organismes.1.is_new', true);
        $this->send('POST', '/organismes', ['name' => 'mci'])->assertOk()->assertJsonCount(2, 'data.organismes');
        $this->assertDatabaseHas('organismes', ['name' => 'MUTUELLE ÉLITE', 'type' => 'mutuelle', 'declared_by_type' => 'pharmacy', 'declared_by_id' => $this->pharmacy->id]);

        $this->send('DELETE', "/organismes/{$mci->id}")->assertOk()->assertJsonCount(1, 'data.organismes');
        $this->send('DELETE', "/organismes/{$mci->id}")->assertNotFound();
        $this->assertSame(['Prise en charge ajoutée', 'Prise en charge ajoutée', 'Prise en charge retirée'], $this->pharmacy->activities()->orderBy('id')->pluck('action')->all());
    }

    public function test_organismes_are_confirmed_every_quarter(): void
    {
        $this->send('GET')->assertJsonPath('data.organismes_to_confirm', true);
        $this->send('POST', '/organismes/confirm')->assertOk()->assertJsonPath('data.organismes_to_confirm', false);
        $this->travelTo('2026-12-31 23:00:00');
        $this->send('GET')->assertJsonPath('data.organismes_to_confirm', false);
        $this->travelTo('2027-01-01 00:00:00');
        $this->send('GET')->assertJsonPath('data.organismes_to_confirm', true);
    }

    public function test_garde_calendar_only_shows_published_plannings_of_the_pharmacy(): void
    {
        $december = GardePlanning::create(['month' => '2026-12', 'status' => 'published', 'published_at' => '2026-11-30 09:00:00']);
        $january = GardePlanning::create(['month' => '2027-01']);
        $other = Pharmacy::create(['code' => 'OFF-0200', 'name' => 'Autre', 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active']);
        foreach ([[$december, $this->pharmacy, '2026-12-05'], [$december, $this->pharmacy, '2026-12-26'], [$december, $other, '2026-12-12'], [$january, $this->pharmacy, '2027-01-16']] as [$planning, $pharmacy, $day]) {
            $planning->shifts()->create(['pharmacy_id' => $pharmacy->id, 'starts_at' => "{$day} 08:00:00", 'ends_at' => now()->parse("{$day} 08:00:00")->addWeek()]);
        }

        $this->getJson('/api/v1/pharmacy/garde')->assertOk()->assertJsonPath('data.month', '2026-12')->assertJsonCount(2, 'data.shifts')
            ->assertJsonPath('data.current.ends_at', '2026-12-12T08:00:00+00:00')->assertJsonPath('data.next.starts_at', '2026-12-26T08:00:00+00:00')->assertJsonPath('data.published_at', '2026-11-30T09:00:00+00:00');
        $this->getJson('/api/v1/pharmacy/garde?month=2027-01')->assertJsonCount(1, 'data.shifts')->assertJsonPath('data.published_at', null);
        $this->getJson('/api/v1/pharmacy/garde?month=janvier')->assertJsonValidationErrors('month');
    }

    private function hours(): array
    {
        $week = ['open' => '07:30', 'close' => '20:00'];

        return ['lun' => $week, 'mar' => $week, 'mer' => $week, 'jeu' => $week, 'ven' => $week, 'sam' => ['open' => '07:30', 'close' => '13:00'], 'dim' => null];
    }

    private function send(string $method, string $path = '', array $data = [])
    {
        $this->app['auth']->forgetGuards();

        return $this->json($method, self::URL.$path, $data);
    }
}
