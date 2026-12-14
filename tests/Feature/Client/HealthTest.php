<?php

namespace Tests\Feature\Client;

use App\Models\Appointment;
use App\Models\CabinetItem;
use App\Models\Client;
use App\Models\Medication;
use App\Models\MedicationIntake;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class HealthTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/client/health';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->travelTo('2026-12-08 10:00:00'); // mardi
        $this->client = $this->patient('RP-10001', '0700000001', 'annuel');
        Sanctum::actingAs($this->client);
    }

    public function test_health_needs_a_plan_that_includes_it(): void
    {
        $this->medication();
        foreach (['mensuel' => 403, 'annuel' => 200] as $plan => $status) {
            $this->client->subscriptions()->update(['plan' => $plan]);
            foreach (['medications', 'intakes', 'appointments', 'cabinet'] as $path) {
                $this->getJson(self::URL."/{$path}")->assertStatus($status);
            }
        }
        $this->travelTo('2027-12-08 10:00:00');
        $this->getJson(self::URL.'/cabinet')->assertForbidden()->assertJsonPath('error', 'subscription_required')->assertJsonPath('service', 'boite_pharmacie');
        $this->assertDatabaseCount('medications', 1); // les données restent
    }

    // --- Rappels de prise

    public function test_day_lists_the_intakes_of_each_frequency(): void
    {
        $names = fn (string $date) => $this->getJson(self::URL."/intakes?date={$date}")->assertOk()->json('data.intakes.*.name');
        $this->medication(['name' => 'Jour', 'times' => ['20:00', '08:00'], 'ends_on' => '2026-12-10']);
        $this->medication(['name' => 'Mardi', 'frequency' => 'weekdays', 'weekdays' => [2], 'times' => ['12:00']]);
        $this->medication(['name' => 'Trois', 'frequency' => 'interval', 'interval_days' => 3, 'times' => ['13:00']]);
        $this->medication(['name' => 'Besoin', 'frequency' => 'as_needed'])->assertJsonPath('data.times', []);

        $this->assertSame(['Jour', 'Mardi', 'Trois', 'Jour'], $names('2026-12-08'));
        $this->assertSame(['Jour', 'Jour'], $names('2026-12-10'));
        $this->assertSame(['Trois'], $names('2026-12-11'));
        $this->assertSame(['Mardi'], $names('2026-12-15'));
        $this->assertSame([], $names('2026-12-07'));
        $this->getJson(self::URL.'/intakes')->assertJsonPath('data.date', '2026-12-08')->assertJsonPath('data.total', 4)->assertJsonPath('data.as_needed.0.name', 'Besoin');
    }

    public function test_intake_is_recorded_once_and_follows_the_stock(): void
    {
        $id = $this->medication(['dose' => 2, 'stock' => 10])->assertCreated()->json('data.id');
        $record = fn (string $status, string $at) => $this->postJson(self::URL."/medications/{$id}/intakes", ['status' => $status, 'scheduled_at' => $at]);
        $record('taken', '2026-12-08T08:00:00+00:00')->assertOk()->assertJsonPath('data.stock', 8);
        $record('taken', '2026-12-08T09:00:00+01:00')->assertJsonPath('data.stock', 8); // même instant
        $record('skipped', '2026-12-08T08:00:00Z')->assertJsonPath('data.stock', 10)->assertJsonPath('data.history.0.status', 'skipped');
        $record('taken', '2026-12-08T20:00:00Z')->assertOk(); // en avance, le jour même
        $record('taken', '2026-12-09T08:00:00Z')->assertUnprocessable()->assertJsonPath('error', 'intake_invalid');
        $record('taken', '2026-12-08T09:00:00Z')->assertUnprocessable();
        $this->assertSame(2, MedicationIntake::count());

        $this->putJson(self::URL."/medications/{$id}", $this->body(['times' => ['21:00']]))->assertOk()->assertJsonPath('data.stock', null);
        $this->getJson(self::URL.'/intakes')->assertJsonPath('data.intakes.*.status', ['skipped', 'taken', 'pending'])->assertJsonPath('data.taken', 1);
        $this->getJson(self::URL.'/intakes?date=2026-12-07')->assertJsonPath('data.intakes', []);
        $this->travel(1)->days();
        $this->getJson(self::URL.'/intakes?date=2026-12-08')->assertJsonPath('data.intakes.2.status', 'missed');
    }

    public function test_as_needed_intakes_are_noted_at_any_time_but_not_twice_in_a_row(): void
    {
        $id = $this->medication(['frequency' => 'as_needed', 'stock' => 8])->json('data.id');
        $this->postJson(self::URL."/medications/{$id}/intakes", ['status' => 'taken'])->assertOk();
        $this->travel(5)->seconds();
        $this->postJson(self::URL."/medications/{$id}/intakes", ['status' => 'taken'])->assertJsonPath('data.stock', 7);
        $this->travel(4)->hours();
        $this->postJson(self::URL."/medications/{$id}/intakes", ['status' => 'taken'])->assertJsonPath('data.stock', 6);
        $this->postJson(self::URL."/medications/{$id}/intakes", ['status' => 'taken', 'scheduled_at' => '2026-12-09 08:00'])->assertUnprocessable();
        $this->getJson(self::URL.'/intakes')->assertJsonPath('data.taken', 2);
    }

    public function test_low_stock_is_announced_only_when_the_treatment_needs_more(): void
    {
        $this->medication(['stock' => 4])->assertJsonPath('data.runs_out_on', '2026-12-10')->assertJsonPath('data.low_stock', true);
        $this->medication(['stock' => 4, 'ends_on' => '2026-12-09'])->assertJsonPath('data.runs_out_on', null)->assertJsonPath('data.low_stock', false);
        $this->medication(['stock' => 20])->assertJsonPath('data.runs_out_on', '2026-12-18')->assertJsonPath('data.low_stock', false);
        $this->medication()->assertJsonPath('data.runs_out_on', null);
    }

    public function test_intake_reminders_are_sent_once_and_only_when_useful(): void
    {
        $id = $this->medication(['times' => ['12:00', '13:00'], 'dosage' => '500', 'dosage_unit' => 'mg'])->json('data.id');
        $this->remindAt('2026-12-08 11:59:00');
        $this->assertSame(0, $this->client->notifications()->count());
        $this->remindAt('2026-12-08 12:00:30');
        $this->remindAt('2026-12-08 12:01:30');
        $this->assertSame(['Amoxicilline 500 mg à 12:00.'], $this->client->notifications()->get()->pluck('data.body')->all());

        $this->postJson(self::URL."/medications/{$id}/intakes", ['status' => 'taken', 'scheduled_at' => '2026-12-08T13:00:00Z'])->assertOk();
        $this->remindAt('2026-12-08 13:00:00'); // déjà prise
        $this->client->update(['notify_health' => false]);
        $this->remindAt('2026-12-09 12:00:00');
        $this->client->update(['notify_health' => true]);
        $this->client->subscriptions()->update(['plan' => 'mensuel']);
        $this->remindAt('2026-12-10 12:00:00');
        $this->assertSame(1, $this->client->notifications()->count());
        $this->client->subscriptions()->update(['plan' => 'annuel']);
        $this->remindAt('2026-12-11 12:07:00'); // la tâche a pris du retard
        $this->assertSame(2, $this->client->notifications()->count());
    }

    // --- Rendez-vous

    public function test_appointments_are_sorted_cancelled_and_restored(): void
    {
        $late = $this->appointment(['reason' => 'Vaccin', 'scheduled_at' => '2026-12-20 09:00'])->assertCreated()->json('data.id');
        $soon = $this->appointment(['remind_before' => '1d'])->assertJsonPath('data.remind_before', '1d')->assertJsonPath('data.remind_at', '2026-12-09T10:00:00+00:00')->json('data.id');
        $this->getJson(self::URL.'/appointments')->assertJsonPath('data.*.id', [$soon, $late])->assertJsonPath('counts', ['upcoming' => 2, 'past' => 0, 'cancelled' => 0]);

        $this->postJson(self::URL."/appointments/{$soon}/restore")->assertConflict();
        $this->postJson(self::URL."/appointments/{$soon}/cancel")->assertOk()->assertJsonPath('data.state', 'cancelled');
        $this->getJson(self::URL.'/appointments?tab=cancelled')->assertJsonPath('data.*.id', [$soon]);
        $this->postJson(self::URL."/appointments/{$soon}/restore")->assertOk()->assertJsonPath('data.state', 'upcoming');
        $this->travelTo('2026-12-11 10:00:00');
        $this->postJson(self::URL."/appointments/{$soon}/cancel")->assertConflict()->assertJsonPath('state', 'past');
        $this->putJson(self::URL."/appointments/{$soon}", ['type' => 'consultation', 'reason' => 'Corrigé', 'scheduled_at' => '2026-12-10 10:00'])->assertOk()->assertJsonPath('data.reason', 'Corrigé');
        $this->putJson(self::URL."/appointments/{$soon}", ['type' => 'consultation', 'reason' => 'x', 'scheduled_at' => '2026-12-09 10:00'])->assertJsonValidationErrors('scheduled_at');

        // Présence, une fois l'heure passée.
        $this->putJson(self::URL."/appointments/{$late}/attendance", ['attended' => true])->assertConflict();
        $this->putJson(self::URL."/appointments/{$soon}/attendance", [])->assertJsonValidationErrors('attended');
        $this->putJson(self::URL."/appointments/{$soon}/attendance", ['attended' => true])->assertOk()->assertJsonPath('data.attended', true);
        $this->putJson(self::URL."/appointments/{$soon}/attendance", ['attended' => null])->assertOk()->assertJsonPath('data.attended', null);
        $this->putJson(self::URL."/appointments/{$soon}/attendance", ['attended' => false])->assertOk()->assertJsonPath('data.attended', false);
    }

    public function test_appointment_reminder_follows_changes(): void
    {
        $id = $this->appointment(['remind_before' => '1d'])->json('data.id');
        $this->appointment(['remind_before' => '1w']); // rappel déjà dépassé à la saisie
        $cancelled = $this->appointment(['remind_before' => '1d'])->json('data.id');
        $this->postJson(self::URL."/appointments/{$cancelled}/cancel");
        $this->remindAt('2026-12-09 10:00:00');
        $this->remindAt('2026-12-09 10:01:00');
        $this->assertSame([$id], $this->client->notifications()->get()->pluck('data.appointment')->all());

        $this->putJson(self::URL."/appointments/{$id}", ['type' => 'consultation', 'reason' => 'Dentiste', 'scheduled_at' => '2026-12-15 10:00', 'remind_before' => '1d'])->assertOk();
        $this->remindAt('2026-12-14 10:00:00');
        $this->assertSame(2, $this->client->notifications()->count());
    }

    // --- Boîte à pharmacie

    public function test_cabinet_expiry_states_and_alert(): void
    {
        $item = fn (string $name, ?string $month, int $alert = 0) => $this->postJson(self::URL.'/cabinet', ['name' => $name, 'form' => 'Sirop', 'quantity' => 1, 'expires_on' => $month, 'alert_days' => $alert])->assertCreated();
        $item('Sans date', null)->assertJsonPath('data.state', 'ok');
        $item('Loin', '2027-06', 30)->assertJsonPath('data.expires_on', '2027-06-30')->assertJsonPath('data.alert_on', '2027-05-31')->assertJsonPath('data.alert_days', 30);
        $item('Bientôt', '2026-12', 7)->assertJsonPath('data.state', 'soon');
        $item('Périmé', '2026-11')->assertJsonPath('data.state', 'expired');
        $this->getJson(self::URL.'/cabinet')->assertJsonPath('data.*.name', ['Périmé', 'Bientôt', 'Loin', 'Sans date']);

        $this->remindAt('2026-12-24 07:59:00');
        $this->assertSame(0, $this->client->notifications()->count());
        $this->remindAt('2026-12-24 08:00:00');
        $this->remindAt('2026-12-25 08:00:00');
        $this->assertSame(['Bientôt expire le 31/12/2026.'], $this->client->notifications()->get()->pluck('data.body')->all());
    }

    public function test_photo_is_replaced_and_deleted_with_the_item(): void
    {
        $id = $this->medication()->json('data.id');
        $upload = fn () => $this->postJson(self::URL."/medications/{$id}/photo", ['photo' => UploadedFile::fake()->image('p.png', 1600, 800)]);
        $this->assertNotNull($upload()->assertOk()->json('data.photo_url'));
        $first = Medication::sole()->photo_path;
        $upload();
        Storage::assertMissing($first);
        $this->assertCount(1, Storage::allFiles());
        $this->putJson(self::URL."/medications/{$id}", $this->body())->assertOk();
        $this->assertNotNull(Medication::sole()->photo_path); // une modification garde la photo
        $this->deleteJson(self::URL."/medications/{$id}")->assertNoContent();
        $this->assertCount(0, Storage::allFiles());
    }

    public function test_fields_limits_and_privacy(): void
    {
        $this->postJson(self::URL.'/medications', [])->assertJsonValidationErrors(['name', 'form', 'frequency', 'times', 'dose', 'starts_on']);
        $this->medication(['frequency' => 'weekdays'])->assertJsonValidationErrors('weekdays');
        $this->medication(['frequency' => 'interval', 'interval_days' => 1])->assertJsonValidationErrors('interval_days');
        $this->medication(['times' => ['25:00'], 'form' => 'Caillou', 'dosage' => '5', 'ends_on' => '2026-12-01'])->assertJsonValidationErrors(['times.0', 'form', 'dosage_unit', 'ends_on']);
        $this->appointment(['scheduled_at' => '2026-12-01 10:00'])->assertJsonValidationErrors('scheduled_at');
        $this->postJson(self::URL.'/cabinet', ['expires_on' => '2026-13', 'alert_days' => 5])->assertJsonValidationErrors(['name', 'form', 'quantity', 'expires_on', 'alert_days']);

        $ids = ['medications' => $this->medication()->json('data.id'), 'appointments' => $this->appointment()->json('data.id'), 'cabinet' => CabinetItem::create(['client_id' => $this->client->id, 'name' => 'x', 'form' => 'Sirop'])->id];
        config(['rapidpharma.health.max_items' => 1]);
        $this->medication()->assertConflict()->assertJsonPath('error', 'too_many_items');

        Sanctum::actingAs($this->patient('RP-10002', '0700000002', 'annuel'));
        foreach ($ids as $path => $id) {
            $this->getJson(self::URL."/{$path}/{$id}")->assertNotFound();
            $this->deleteJson(self::URL."/{$path}/{$id}")->assertNotFound();
            $this->getJson(self::URL."/{$path}")->assertJsonCount(0, 'data');
        }
        $this->postJson(self::URL."/medications/{$ids['medications']}/intakes", ['status' => 'taken', 'scheduled_at' => '2026-12-08 08:00'])->assertNotFound();
        $this->assertSame([1, 1, 1], [Medication::count(), Appointment::count(), CabinetItem::count()]);
    }

    // --- Outils

    private function remindAt(string $time): void
    {
        $this->travelTo($time);
        $this->artisan('health:remind')->assertSuccessful();
    }

    private function medication(array $data = []): TestResponse
    {
        return $this->postJson(self::URL.'/medications', $this->body($data));
    }

    private function body(array $data = []): array
    {
        return $data + ['name' => 'Amoxicilline', 'form' => 'Gélule', 'frequency' => 'daily', 'times' => ['08:00', '20:00'], 'dose' => 1, 'starts_on' => '2026-12-08'];
    }

    private function appointment(array $data = []): TestResponse
    {
        return $this->postJson(self::URL.'/appointments', $data + ['type' => 'consultation', 'reason' => 'Dentiste', 'scheduled_at' => '2026-12-10 10:00']);
    }

    private function patient(string $id, string $phone, string $plan): Client
    {
        $client = Client::create(['public_id' => $id, 'phone' => $phone, 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $client->subscriptions()->create(['plan' => $plan, 'price' => 4000, 'starts_at' => '2026-12-01', 'ends_at' => '2027-11-30']);

        return $client;
    }
}
