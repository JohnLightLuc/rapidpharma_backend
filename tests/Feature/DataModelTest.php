<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Client;
use App\Models\GardePlanning;
use App\Models\Organisme;
use App\Models\Pharmacy;
use App\Models\Review;
use App\Models\SearchCode;
use App\Models\Ticket;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use ReflectionClass;
use ReflectionMethod;
use Tests\TestCase;

class DataModelTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_model_matches_its_table_casts_and_relations(): void
    {
        foreach (glob(app_path('Models/*.php')) as $file) {
            $class = 'App\\Models\\'.basename($file, '.php');
            /** @var Model $model */
            $model = new $class;
            $columns = Schema::getColumnListing($model->getTable());
            $this->assertNotEmpty($columns, "$class : table absente");

            foreach (array_keys($model->getCasts()) as $column) {
                $this->assertContains($column, $columns, "$class : cast sur une colonne absente");
            }
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = (string) $method->getReturnType();
                if ($method->class === $class && is_subclass_of($type, Relation::class) && $type !== MorphTo::class) {
                    $model->{$method->name}()->get(); // échoue si une clé ou une table n'existe pas
                    $class::query()->has($method->name)->get();
                }
            }
        }
    }

    public function test_full_journey_from_code_to_review(): void
    {
        [$client, $pharmacy] = [$this->client(), $this->pharmacy()];
        $agent = $pharmacy->users()->create(['name' => 'Aminata', 'phone' => '0544210987', 'rights' => ['reply', 'retrait']]);
        $code = SearchCode::create(['code' => 'K7P 42Q', 'pharmacy_id' => $pharmacy->id, 'channel' => 'comptoir', 'issued_by' => $agent->id, 'issued_at' => now(), 'expires_at' => now()->addDay()]);
        $search = $client->searches()->create(['ref' => 'RQ-1', 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [['n' => 'Coartem', 'q' => 1]], 'lat' => 5.33, 'lng' => -4.07, 'closes_at' => now()->addMinutes(30)]);
        $answer = ['pharmacy_id' => $pharmacy->id, 'pharmacy_user_id' => $agent->id, 'kind' => 'all', 'lines' => [], 'total' => 4800, 'answer_seconds' => 48];
        $response = $search->responses()->create($answer);
        $payment = $client->payments()->create(['ref' => 'PAY-1', 'purpose' => 'reservation_fee', 'method' => 'wave', 'amount' => 100, 'search_response_id' => $response->id, 'provider_ref' => 'W-1']);
        $reservation = $search->reservations()->create(['search_response_id' => $response->id, 'pharmacy_id' => $pharmacy->id, 'client_id' => $client->id, 'payment_id' => $payment->id, 'pickup_code' => 'RX7 K49', 'fee' => 100, 'fee_pharmacy' => 30, 'fee_platform' => 70, 'total_counter' => 4800, 'paid_at' => now(), 'expires_at' => now()->addHours(4)]);
        $reservation->update(['status' => 'picked', 'picked_at' => now(), 'picked_by' => $agent->id, 'counter_payment' => 'especes', 'prescription_checked' => true]);
        Review::create(['client_id' => $client->id, 'search_id' => $search->id, 'reservation_id' => $reservation->id, 'pharmacy_id' => $pharmacy->id, 'rating' => 5, 'tags' => ['Réponse rapide']]);

        $this->assertTrue($payment->fresh()->reservation->agent->is($agent));
        $this->assertSame(['Réponse rapide'], $reservation->fresh()->review->tags);

        $this->expectException(UniqueConstraintViolationException::class);
        $search->responses()->create($answer);
    }

    public function test_operator_confirmation_cannot_be_recorded_twice(): void
    {
        $client = $this->client();
        $data = ['purpose' => 'recharge', 'method' => 'wave', 'amount' => 500];
        $client->payments()->create($data + ['ref' => 'P1']);
        $client->payments()->create($data + ['ref' => 'P2']); // sans référence opérateur : en attente
        $client->payments()->create($data + ['ref' => 'P3', 'provider_ref' => 'W-1']);

        $this->expectException(UniqueConstraintViolationException::class);
        $client->payments()->create($data + ['ref' => 'P4', 'provider_ref' => 'W-1']);
    }

    public function test_tokens_use_short_account_names_and_logout_removes_the_device(): void
    {
        $client = $this->client();
        $token = $client->createToken('iphone')->accessToken;
        $client->pushDevices()->create(['platform' => 'ios', 'token' => 'abc', 'personal_access_token_id' => $token->id]);
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_type' => 'client']);

        $token->delete();
        $this->assertDatabaseCount('push_devices', 0);
    }

    public function test_article_can_be_a_draft_and_message_can_be_a_photo_only(): void
    {
        [$client, $pharmacy] = [$this->client(), $this->pharmacy()];
        $article = $pharmacy->articles()->create(['author' => 'Dr Koné', 'title' => 'Rhume', 'type' => 'astuce', 'body' => '…', 'status' => 'draft']);
        $article->likers()->attach($client);
        $message = $pharmacy->conversations()->create(['client_id' => $client->id, 'article_id' => $article->id])
            ->messages()->create(['from' => 'client', 'attachment_path' => 'x.jpg', 'attachment_kind' => 'photo']);

        $this->assertNull($message->fresh()->body);
        $this->assertSame(1, $client->likedArticles()->count());
    }

    public function test_organisme_name_is_stored_in_uppercase(): void
    {
        $this->assertSame('MUTUELLE ÉLITE', Organisme::create(['name' => ' mutuelle   élite ', 'type' => 'mutuelle'])->fresh()->name);
    }

    public function test_phone_belongs_to_a_single_pharmacy_member(): void
    {
        $member = ['name' => 'Aminata', 'phone' => '0544210987', 'rights' => []];
        $this->pharmacy()->users()->create($member);
        $other = Pharmacy::create(['code' => 'OFF-0142', 'name' => 'Du Plateau', 'commune' => 'Plateau', 'titulaire' => 'Dr Brou']);

        $this->expectException(UniqueConstraintViolationException::class);
        $other->users()->create($member);
    }

    public function test_garde_shift_has_real_dates_and_cannot_be_duplicated(): void
    {
        $pharmacy = $this->pharmacy();
        $planning = GardePlanning::create(['month' => '2026-12']);
        $shift = ['pharmacy_id' => $pharmacy->id, 'starts_at' => '2026-12-12 08:00:00', 'ends_at' => '2026-12-19 08:00:00'];
        $planning->shifts()->create($shift);
        $this->assertTrue($pharmacy->gardeShifts()->first()->starts_at->isSaturday());

        $this->expectException(UniqueConstraintViolationException::class);
        $planning->shifts()->create($shift);
    }

    public function test_admin_has_tokens_and_access_by_role(): void
    {
        $admin = Admin::create(['name' => 'Yves Brou', 'email' => 'yves@example.test', 'role' => 'support', 'status' => 'active']);
        $admin->createToken('back office');
        $this->assertDatabaseHas('personal_access_tokens', ['tokenable_type' => 'admin']);

        $this->assertTrue($admin->canWrite('tickets'));
        $this->assertTrue($admin->canRead('subs'));
        $this->assertFalse($admin->canWrite('subs'));
        $this->assertFalse($admin->canRead('treso'));
        $this->assertTrue(Admin::make(['role' => 'super'])->canWrite('treso'));
        $this->assertFalse(Admin::make(['role' => 'inconnu'])->canRead('dash'));
    }

    public function test_ticket_requester_is_a_client_or_a_pharmacy(): void
    {
        $ticket = ['subject' => 'Recrédit', 'category' => 'recredit'];
        [$client, $pharmacy] = [$this->client(), $this->pharmacy()];

        $this->assertTrue(Ticket::create($ticket + ['ref' => 'TK-1', 'origin' => 'client', 'requester_id' => $client->id])->requester->is($client));
        $this->assertTrue(Ticket::create($ticket + ['ref' => 'TK-2', 'origin' => 'pharmacy', 'requester_id' => $pharmacy->id])->requester->is($pharmacy));
    }

    private function client(): Client
    {
        return Client::create(['public_id' => 'RP-48213', 'phone' => '0708123456', 'nom' => 'Kouadio', 'prenoms' => 'Aya']);
    }

    private function pharmacy(): Pharmacy
    {
        return Pharmacy::create(['code' => 'OFF-0141', 'name' => 'Les Flamboyants', 'commune' => 'Yopougon', 'titulaire' => 'Dr Koné', 'status' => 'active']);
    }
}
