<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Article;
use App\Models\Client;
use App\Models\Medication;
use App\Models\Pharmacy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Chiffres anonymes de l'espace santé et liste des conseils du back office. */
class HealthArticleTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin';

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        $this->admin('support');
    }

    public function test_health_access(): void
    {
        $this->getJson(self::URL.'/health')->assertOk()->assertJsonPath('data.reminders', ['masked' => false, 'patients' => 0, 'figures' => ['active' => 0]])->assertJsonPath('data.intakes.figures.adherence', null);
        $this->getJson(self::URL.'/health?month=decembre')->assertUnprocessable();
        $this->admin('fin');
        $this->getJson(self::URL.'/health')->assertForbidden();
    }

    public function test_small_groups_are_masked(): void
    {
        foreach (range(1, 4) as $n) {
            $client = $this->client($n);
            $this->medication($client);
            $client->cabinetItems()->create(['name' => 'Doliprane', 'form' => 'Comprimé', 'expires_on' => '2026-11-30']);
            $client->appointments()->create(['type' => 'consultation', 'reason' => 'Suivi', 'scheduled_at' => '2026-12-20 09:00:00']);
        }
        $response = $this->getJson(self::URL.'/health')->assertOk()->assertJsonPath('data.subscribers', 4);
        foreach (['reminders', 'intakes', 'appointments', 'cabinet'] as $part) {
            $response->assertJsonPath("data.{$part}.masked", true)->assertJsonPath("data.{$part}.patients", null)->assertJsonPath("data.{$part}.figures", null);
        }

        $this->medication($this->client(5));
        $this->getJson(self::URL.'/health')->assertJsonPath('data.reminders.patients', 5)->assertJsonPath('data.cabinet.masked', true);
    }

    public function test_intakes_of_the_last_30_days(): void
    {
        foreach (range(1, 5) as $n) {
            $medication = $this->medication($this->client($n)); // créé le 10 à midi : 1re prise le 11
            $medication->intakes()->create(['scheduled_at' => '2026-12-11 08:00:00', 'status' => 'taken']);
            $medication->intakes()->create(['scheduled_at' => '2026-12-12 08:00:00', 'status' => 'skipped']);
            $medication->intakes()->create(['scheduled_at' => '2026-12-15 08:00:00', 'status' => 'taken']); // aujourd'hui : pas compté
        }
        // Ni les médicaments pris si besoin, ni les patients sans l'abonnement annuel
        $this->medication(Client::where('public_id', 'RP-1')->sole(), ['frequency' => 'as_needed', 'times' => []]);
        $this->medication($this->client(6, 'mensuel'));

        $this->getJson(self::URL.'/health')->assertOk()
            ->assertJsonPath('data.reminders', ['masked' => false, 'patients' => 5, 'figures' => ['active' => 5]])
            ->assertJsonPath('data.intakes', ['days' => 30, 'masked' => false, 'patients' => 5, 'figures' => ['taken' => 5, 'skipped' => 5, 'missed' => 10, 'total' => 20, 'adherence' => 25, 'peak_hour' => 8]]);

        // Les heures changent : les jours déjà notés ne deviennent pas manqués
        Medication::query()->update(['times' => '["09:00"]']);
        $this->getJson(self::URL.'/health')->assertJsonPath('data.intakes.figures.missed', 10);
    }

    public function test_appointments_and_cabinet_are_aggregated_without_names(): void
    {
        foreach (range(1, 5) as $n) {
            $client = $this->client($n);
            foreach (['2026-12-14', '2027-01-14', '2027-01-15', '2027-03-15', '2027-03-16', null] as $date) {
                $client->cabinetItems()->create(['name' => 'Coartem', 'form' => 'Comprimé', 'expires_on' => $date]);
            }
            $client->appointments()->create(['type' => 'consultation', 'reason' => 'Dépistage', 'scheduled_at' => '2026-12-02 09:00:00']);
            $client->appointments()->create(['type' => 'vaccination', 'reason' => 'Rappel', 'scheduled_at' => '2026-12-20 09:00:00']);
            $client->appointments()->create(['type' => 'vaccination', 'reason' => 'Rappel', 'scheduled_at' => '2026-12-21 09:00:00', 'cancelled_at' => now()]);
            $client->appointments()->create(['type' => 'vaccination', 'reason' => 'Rappel', 'scheduled_at' => '2027-01-01 00:00:00']);
        }
        $response = $this->getJson(self::URL.'/health')->assertOk()
            ->assertJsonPath('data.appointments', ['month' => '2026-12', 'masked' => false, 'patients' => 5, 'figures' => ['total' => 15, 'upcoming' => 5, 'past' => 5, 'cancelled' => 5, 'attended' => 0, 'missed' => 0, 'reminder_due' => 0, 'reminder_sent' => 0]])
            ->assertJsonPath('data.cabinet.figures', ['items' => 30, 'expired' => 5, 'within_30_days' => 5, 'within_90_days' => 10, 'valid' => 5, 'no_date' => 5, 'alerted_this_month' => 0]);
        foreach (['Coartem', 'Dépistage', 'Kouassi', 'RP-1', '0500000001'] as $private) {
            $this->assertStringNotContainsString($private, json_encode($response->json(), JSON_UNESCAPED_UNICODE));
        }
        $this->getJson(self::URL.'/health?month=2027-01')->assertJsonPath('data.appointments.figures.total', 5);
    }

    public function test_published_articles_are_listed_and_filtered(): void
    {
        $plateau = $this->pharmacy('OFF-0001', 'Pharmacie Plateau');
        $riviera = $this->pharmacy('OFF-0002', 'Pharmacie Riviera');
        $old = $this->article($plateau, ['title' => 'Bien dormir', 'published_at' => '2026-12-01']);
        $new = $this->article($riviera, ['title' => 'Paludisme', 'type' => 'astuce', 'theme' => 'Paludisme', 'published_at' => '2026-12-10']);
        $removed = $this->article($plateau, ['title' => 'Retiré', 'status' => 'removed']);
        $this->article($plateau, ['title' => 'Brouillon', 'status' => 'draft']);
        $old->touch(); // modifié en dernier, mais publié avant

        $ids = fn (string $query) => $this->getJson(self::URL."/articles?{$query}")->assertOk()->json('data.*.id');
        $this->assertSame([$new->id, $old->id], $ids('status=published'));
        $this->assertSame([$new->id], $ids('status=published&type=astuce'));
        $this->assertSame([$new->id], $ids('status=published&theme=Paludisme'));
        $this->assertSame([$old->id], $ids('status=published&pharmacy=OFF-0001'));
        $this->assertSame([$new->id], $ids('status=published&q=Riviera'));
        $this->assertSame([$old->id], $ids('status=published&q=dormir'));
        $this->assertSame([], $ids('status=published&q=Retir'));
        $this->assertEqualsCanonicalizing([$new->id, $old->id, $removed->id], $ids('status=all'));
        $this->getJson(self::URL.'/articles?status=published&q=dormir')->assertJsonPath('counts.published', 2)->assertJsonPath('counts.removed', 1);
        $this->getJson(self::URL.'/articles?status=draft')->assertUnprocessable();
        $this->getJson(self::URL.'/articles')->assertJsonPath('counts.all', 3)->assertJsonPath('summary.published', 2)
            ->assertJsonPath('summary.types', ['astuce' => 1, 'conseil' => 1])->assertJsonPath('summary.shares_30d', ['whatsapp' => 0, 'facebook' => 0, 'sms' => 0, 'copy' => 0, 'other' => 0]);
    }

    private function client(int $n, string $plan = 'annuel'): Client
    {
        $client = Client::create(['public_id' => "RP-{$n}", 'phone' => "050000000{$n}", 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $client->subscriptions()->create(['plan' => $plan, 'price' => 4000, 'starts_at' => '2026-12-01', 'ends_at' => '2027-11-30']);

        return $client;
    }

    private function medication(Client $client, array $data = []): Medication
    {
        $medication = $client->medications()->make($data + ['name' => 'Amlodipine', 'form' => 'Comprimé', 'frequency' => 'daily', 'times' => ['08:00'], 'dose' => 1, 'starts_on' => '2026-12-10']);
        $medication->created_at = '2026-12-10 12:00:00';
        $medication->save();

        return $medication;
    }

    private function pharmacy(string $code, string $name): Pharmacy
    {
        return Pharmacy::create(['code' => $code, 'name' => $name, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active'])->refresh();
    }

    private function article(Pharmacy $pharmacy, array $data): Article
    {
        return $pharmacy->articles()->create($data + ['author' => 'Dr', 'type' => 'conseil', 'theme' => 'Médicaments', 'body' => 'Texte', 'status' => 'published'])->refresh();
    }

    private function admin(string $role): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(Admin::firstOrCreate(['email' => "{$role}@example.test"], ['name' => $role, 'role' => $role, 'status' => 'active'])->refresh());
    }
}
