<?php

namespace Tests\Feature;

use App\Models\Client;
use App\Models\Payment;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Models\Reservation;
use App\Models\Search;
use App\Models\SearchCode;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** De la réponse d'une pharmacie au retrait des produits. */
class ReservationTest extends TestCase
{
    use RefreshDatabase;

    private const API = '/api/v1/client';

    private const PRO = '/api/v1/pharmacy/reservations';

    private Client $client;

    private Pharmacy $first;

    private Pharmacy $second;

    private Pharmacy $silent;

    private Search $search;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = $this->patient('0700000001', 'RP-10001', 250);
        [$this->first, $this->second, $this->silent] = array_map($this->pharmacy(...), ['OFF-0001', 'OFF-0002', 'OFF-0003']);
        $this->search = $this->search('RQ-1', 'K7P 42Q');
    }

    public function test_patient_sees_prices_pays_the_fee_and_the_search_stops(): void
    {
        Storage::put('searches/o.jpg', 'x');
        $this->search->update(['media_path' => 'searches/o.jpg']);
        $this->as($this->client)->getJson($this->quoteUrl($this->first))->assertOk()
            ->assertJsonPath('data.items', [['n' => 'Amoxicilline', 'q' => 2, 'unit_price' => 1500]])->assertJsonPath('data.missing', ['Paracétamol'])
            ->assertJsonPath('data.total_counter', 3000)->assertJsonPath('data.fee', 100)->assertJsonPath('data.expires_at', '2026-12-08T14:00:00+00:00')->assertJsonPath('data.wallet', 250);

        $this->reserve($this->first)->assertCreated()->assertJsonPath('data.status', 'to_confirm')->assertJsonPath('data.total_counter', 3000)
            ->assertJsonPath('data.fee_pharmacy', 30)->assertJsonPath('data.fee_platform', 70)->assertJsonPath('data.expires_at', '2026-12-08T14:00:00+00:00');
        $reservation = Reservation::sole();
        $this->assertMatchesRegularExpression('/^R[A-HJ-NP-Z2-9]{2} [A-HJ-NP-Z2-9]{3}$/', $reservation->pickup_code);
        $this->assertSame(150, $this->client->fresh()->wallet);
        $this->assertDatabaseHas('payments', ['id' => $reservation->payment_id, 'purpose' => 'reservation_fee', 'method' => 'wallet', 'amount' => 100, 'status' => 'success']);
        $this->assertDatabaseHas('wallet_transactions', ['type' => 'reservation_fee', 'amount' => -100, 'reference' => $reservation->payment->ref]);

        Storage::assertMissing('searches/o.jpg');
        $this->assertSame('expired', $this->silent->dispatches()->sole()->state);
        $this->assertSame(0, $this->silent->fresh()->unanswered_streak);
        $this->as($this->client)->getJson(self::API.'/searches/RQ-1')->assertJsonPath('data.status', 'reserved')->assertJsonPath('data.can_reserve', false)
            ->assertJsonPath('data.reservation.pickup_code', $reservation->pickup_code)->assertJsonPath('data.responses.0.can_reserve', false);
        $this->as($this->client)->getJson(self::API.'/searches')->assertJsonPath('data.0.reservation.pharmacy', 'OFF-0001');
    }

    public function test_only_one_offer_can_be_reserved_per_search(): void
    {
        $id = $this->reserve($this->first)->json('data.id');
        $this->reserve($this->second)->assertConflict()->assertJsonPath('error', 'already_reserved')->assertJsonPath('reservation', $id);
        $this->as($this->client)->getJson($this->quoteUrl($this->second))->assertConflict();
        $this->assertSame([150, 1], [$this->client->fresh()->wallet, Payment::count()]);
    }

    public function test_nothing_is_kept_when_the_reservation_is_not_possible(): void
    {
        $this->client->update(['wallet' => 99]);
        $this->reserve($this->first)->assertStatus(402)->assertJsonPath('error', 'wallet_insufficient');
        $this->client->update(['wallet' => 250]);
        $this->as($this->client)->postJson(self::API.'/searches/RQ-1/reservations', ['response_id' => 1, 'method' => 'wave'])->assertJsonValidationErrors('method');
        $this->first->update(['status' => 'suspended']);
        $this->reserve($this->first)->assertConflict()->assertJsonPath('error', 'not_reservable');
        $this->second->responses()->update(['kind' => 'none']);
        $this->reserve($this->second)->assertJsonPath('error', 'not_reservable');
        $this->first->update(['status' => 'active']);
        Setting::create(['key' => 'reservation', 'value' => ['enabled' => false]]);
        $this->reserve($this->first)->assertForbidden()->assertJsonPath('error', 'reservations_disabled');
        $this->as($this->first)->getJson(self::PRO)->assertJsonPath('enabled', false);

        $this->assertSame(['answered', null, 0, 0, 250], [$this->search->fresh()->status, $this->search->fresh()->ended_at, Payment::count(), Reservation::count(), $this->client->fresh()->wallet]);
    }

    public function test_answers_stay_reservable_until_the_code_expires(): void
    {
        $this->travel(2)->hours();
        $this->as($this->client)->getJson(self::API.'/searches/RQ-1')->assertJsonPath('data.can_reserve', true)->assertJsonPath('data.ended_at', '2026-12-08T10:30:00+00:00');
        $this->travel(23)->hours();
        $this->reserve($this->first)->assertConflict()->assertJsonPath('error', 'search_ended');
    }

    public function test_a_stopped_search_cannot_be_reserved(): void
    {
        $this->as($this->client)->postJson(self::API.'/searches/RQ-1/stop', ['reason' => 'satisfait'])->assertOk();
        $this->reserve($this->first)->assertConflict()->assertJsonPath('status', 'stopped');
    }

    public function test_fee_share_and_delay_follow_the_settings(): void
    {
        Setting::create(['key' => 'reservation', 'value' => ['fee' => 155, 'pharmacy_share' => 50, 'hold_hours' => 2]]);
        $this->reserve($this->first)->assertJsonPath('data.fee', 155)->assertJsonPath('data.fee_pharmacy', 78)->assertJsonPath('data.fee_platform', 77)->assertJsonPath('data.expires_at', '2026-12-08T12:00:00+00:00');
    }

    public function test_pharmacy_confirms_then_hands_over_with_the_code(): void
    {
        $id = $this->reserve($this->first)->json('data.id');
        $code = Reservation::sole()->pickup_code;
        $list = $this->as($this->first)->getJson(self::PRO)->assertOk()->assertJsonPath('data.0.patient', '07 •• •• •• 01')->assertJsonPath('data.0.request.code', 'K7P 42Q')->assertJsonPath('counts', ['to_confirm' => 1, 'to_pickup' => 0, 'picked' => 0, 'expired' => 0]);
        foreach (['Aya', 'ouassi', '0700000001', 'RP-10001'] as $private) {
            $this->assertStringNotContainsString($private, $list->getContent());
        }

        $this->pickup($this->first, $code)->assertConflict()->assertJsonPath('error', 'reservation_to_confirm');
        $this->as($this->first)->postJson(self::PRO."/{$id}/confirm")->assertOk()->assertJsonPath('data.status', 'to_pickup');
        $this->as($this->first)->postJson(self::PRO."/{$id}/confirm")->assertConflict()->assertJsonPath('error', 'reservation_to_pickup');
        $this->as($this->first)->postJson(self::PRO."/{$id}/refuse", ['reason' => 'Rupture'])->assertConflict();

        $this->as($this->first)->postJson(self::PRO.'/lookup', ['code' => 'RAPIDPHARMA-RETRAIT-'.str_replace(' ', '', $code)])->assertOk()->assertJsonPath('data.total_counter', 3000);
        $this->as($this->second)->postJson(self::PRO.'/lookup', ['code' => $code])->assertNotFound()->assertJsonPath('error', 'pickup_code_unknown');
        $this->pickup($this->first, $code, ['prescription_checked' => false])->assertJsonValidationErrors('prescription_checked');
        $this->pickup($this->first, strtolower($code))->assertOk()->assertJsonPath('data.status', 'picked')->assertJsonPath('data.pickup.agent', 'Dr OFF-0001');
        $this->pickup($this->first, $code)->assertConflict()->assertJsonPath('error', 'reservation_picked');

        $this->as($this->client)->getJson(self::API."/reservations/{$id}")->assertJsonPath('data.pickup.payment', 'wave')->assertJsonPath('data.pickup.role', 'titulaire');
        $this->assertSame(['reservation.confirmed', 'reservation.picked'], $this->client->notifications()->pluck('type')->sort()->values()->all());
        $this->travel(5)->hours();
        $this->artisan('reservations:expire');
        $this->assertSame('picked', Reservation::sole()->status);
    }

    public function test_refusal_refunds_once_and_lets_the_patient_choose_another_answer(): void
    {
        $id = $this->reserve($this->first)->json('data.id');
        $this->as($this->first)->postJson(self::PRO."/{$id}/refuse")->assertJsonValidationErrors('reason');
        $this->as($this->second)->postJson(self::PRO."/{$id}/refuse", ['reason' => 'x'])->assertNotFound();
        $this->as($this->first)->postJson(self::PRO."/{$id}/refuse", ['reason' => 'Produit vendu'])->assertOk()->assertJsonPath('data.status', 'refused')->assertJsonPath('data.fee_pharmacy', 0);
        $this->as($this->first)->postJson(self::PRO."/{$id}/refuse", ['reason' => 'Produit vendu'])->assertConflict();
        $this->assertSame([250, 'refunded'], [$this->client->fresh()->wallet, Payment::sole()->status]);
        $this->as($this->client)->getJson(self::API."/reservations/{$id}")->assertJsonPath('data.refunded', true)->assertJsonPath('data.refusal_reason', 'Produit vendu');

        $this->reserve($this->first)->assertConflict()->assertJsonPath('error', 'not_reservable');
        $this->reserve($this->second)->assertCreated();
        $this->assertSame([150, 'reserved'], [$this->client->fresh()->wallet, $this->search->fresh()->status]);
        $this->as($this->first)->getJson(self::PRO.'?tab=expired')->assertJsonCount(1, 'data');
    }

    public function test_confirmed_but_not_picked_up_expires_without_refund(): void
    {
        $id = $this->reserve($this->first)->json('data.id');
        $this->as($this->first)->postJson(self::PRO."/{$id}/confirm");
        $this->travel(4)->hours();
        $this->pickup($this->first, Reservation::sole()->pickup_code)->assertConflict()->assertJsonPath('error', 'reservation_expired');
        $this->as($this->client)->getJson(self::API."/reservations/{$id}")->assertJsonPath('data.status', 'expired')->assertJsonPath('data.refunded', false);
        $this->assertSame([150, 'success'], [$this->client->fresh()->wallet, Payment::sole()->status]);
        $this->reserve($this->second)->assertConflict()->assertJsonPath('error', 'already_reserved');
        $told = $this->first->titulaireAccount->notifications()->where('type', 'reservation.expired')->sole();
        $this->assertSame(['Produits non retirés', "Le patient n'est pas venu (code ".Reservation::sole()->pickup_code.'). Vous pouvez remettre les produits en rayon.', $id], [$told->data['title'], $told->data['body'], $told->data['reservation']]);
    }

    public function test_patient_is_reminded_once_an_hour_before_the_pickup_deadline(): void
    {
        $id = $this->reserve($this->first)->json('data.id');
        $this->artisan('reservations:expire');
        $this->as($this->first)->postJson(self::PRO."/{$id}/confirm");
        $reminders = fn () => $this->client->notifications()->where('type', 'reservation.reminder');

        $this->travel(2)->hours();
        $this->artisan('reservations:expire');
        $this->assertSame(0, $reminders()->count());

        $this->travel(61)->minutes();
        $this->artisan('reservations:expire');
        $this->artisan('reservations:expire');
        $reminder = $reminders()->sole();
        $this->assertSame([$id, 'RQ-1', 'OFF-0001 les garde jusqu\'à 14:00. Code de retrait : '.Reservation::sole()->pickup_code.'.'], [$reminder->data['reservation'], $reminder->data['search'], $reminder->data['body']]);
    }

    public function test_never_confirmed_reservations_are_refunded_by_the_scheduled_task(): void
    {
        $this->search('RQ-2', 'M7Q 52H');
        $this->reserve($this->first);
        $this->reserve($this->first, 'RQ-2')->assertCreated();
        $this->assertSame(50, $this->client->fresh()->wallet);
        $this->travel(4)->hours();
        $this->artisan('reservations:expire');
        $this->artisan('reservations:expire');
        $this->assertSame(['expired', 'expired'], Reservation::pluck('status')->all());
        $this->assertSame([250, 4], [$this->client->fresh()->wallet, $this->client->walletTransactions()->count()]);
        $this->assertSame(['Mise de côté expirée', 'Mise de côté expirée'], $this->first->titulaireAccount->notifications()->where('type', 'reservation.expired')->get()->pluck('data.title')->all());
        $this->assertSame(0, $this->client->notifications()->where('type', 'reservation.reminder')->count());
        $this->reserve($this->second)->assertCreated();
    }

    public function test_several_overdue_searches_are_closed_together(): void
    {
        $other = $this->search('RQ-2', 'M7Q 52H');
        Search::query()->update(['status' => 'diffusing', 'cost' => 100]);
        $this->travel(31)->minutes();
        $this->artisan('searches:close');
        $this->assertSame(['recredited', 'recredited'], [$this->search->fresh()->status, $other->fresh()->status]);
        $this->assertSame(450, $this->client->fresh()->wallet);
    }

    public function test_review_comes_after_the_pickup_and_reaches_the_pharmacy(): void
    {
        $review = fn (array $data = []) => $this->as($this->client)->postJson(self::API.'/searches/RQ-1/review', $data + ['rating' => 5, 'tags' => ['Réponse rapide'], 'comment' => 'Merci']);
        $review()->assertConflict()->assertJsonPath('error', 'review_too_early');
        $id = $this->reserve($this->first)->json('data.id');
        $review()->assertConflict();
        $this->as($this->first)->postJson(self::PRO."/{$id}/confirm");
        $this->pickup($this->first, Reservation::sole()->pickup_code)->assertOk();
        $review(['rating' => 6, 'tags' => ['Autre']])->assertJsonValidationErrors(['rating', 'tags.0']);
        $review()->assertCreated()->assertJsonPath('data.rating', 5);
        $review()->assertConflict()->assertJsonPath('error', 'already_reviewed');
        $this->as($this->first)->getJson(self::PRO."/{$id}")->assertJsonPath('data.review.comment', 'Merci');
        $told = $this->first->titulaireAccount->notifications()->where('type', 'review.new')->sole();
        $this->assertSame(['Nouvel avis patient', '★★★★★ « Merci »', $id, 5], [$told->data['title'], $told->data['body'], $told->data['reservation'], $told->data['rating']]);
        $this->assertSame(0, $this->second->titulaireAccount->notifications()->count());
        $this->as($this->client)->getJson(self::API.'/searches/RQ-1')->assertJsonPath('data.review.rating', 5);
    }

    public function test_rights_privacy_and_tabs(): void
    {
        $id = $this->reserve($this->first)->json('data.id');
        $member = $this->first->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['reply']])->refresh();
        $this->as($member)->getJson(self::PRO)->assertForbidden()->assertJsonPath('right', 'retrait');
        $this->as($this->second)->getJson(self::PRO."/{$id}")->assertNotFound();
        $other = $this->patient('0700000002', 'RP-10002', 500);
        $this->as($other)->getJson(self::API."/reservations/{$id}")->assertNotFound();
        $this->as($other)->getJson($this->quoteUrl($this->first))->assertNotFound();

        $this->as($this->client)->getJson(self::API.'/reservations?tab=active')->assertJsonCount(1, 'data')->assertJsonPath('active_count', 1);
        $this->as($this->client)->getJson(self::API.'/reservations?tab=picked')->assertJsonCount(0, 'data');
        $dispatch = $this->first->dispatches()->sole()->id;
        $this->as($this->first)->getJson("/api/v1/pharmacy/requests/{$dispatch}")->assertJsonPath('data.reservation.id', $id);
        $this->first->update(['status' => 'suspended']);
        $this->as($this->first)->postJson(self::PRO."/{$id}/confirm")->assertForbidden();
        $this->as($this->first)->postJson(self::PRO."/{$id}/refuse", ['reason' => 'Fermée'])->assertOk(); // le patient est recrédité
    }

    // --- Outils

    private function quoteUrl(Pharmacy $pharmacy): string
    {
        return self::API."/searches/RQ-1/responses/{$this->responseId($pharmacy, 'RQ-1')}";
    }

    private function reserve(Pharmacy $pharmacy, string $ref = 'RQ-1'): TestResponse
    {
        return $this->as($this->client)->postJson(self::API."/searches/{$ref}/reservations", ['response_id' => $this->responseId($pharmacy, $ref), 'method' => 'wallet']);
    }

    private function responseId(Pharmacy $pharmacy, string $ref): int
    {
        return $pharmacy->responses()->whereRelation('search', 'ref', $ref)->sole()->id;
    }

    private function pickup(Pharmacy $pharmacy, string $code, array $data = []): TestResponse
    {
        return $this->as($pharmacy)->postJson(self::PRO.'/pickup', $data + ['code' => $code, 'counter_payment' => 'wave', 'prescription_checked' => true]);
    }

    /** Recherche en cours : deux pharmacies ont répondu, la troisième pas encore. */
    private function search(string $ref, string $code): Search
    {
        $code = SearchCode::create(['code' => $code, 'pharmacy_id' => $this->silent->id, 'channel' => 'comptoir', 'client_id' => $this->client->id, 'issued_at' => now(), 'expires_at' => now()->addDay(), 'used_at' => now()]);
        $search = $this->client->searches()->create(['ref' => $ref, 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [['n' => 'Amoxicilline', 'q' => 2], ['n' => 'Paracétamol', 'q' => 1]], 'lat' => 5.34, 'lng' => -4.0, 'radius_km' => 3, 'zone_label' => 'Ma position', 'cost' => 0, 'status' => 'answered', 'closes_at' => now()->addMinutes(30)])->refresh();
        foreach ([$this->first, $this->second, $this->silent] as $pharmacy) {
            $answered = ! $pharmacy->is($this->silent);
            $search->dispatches()->create(['pharmacy_id' => $pharmacy->id, 'distance_km' => 1, 'state' => $answered ? 'answered' : 'new']);
            if ($answered) {
                $search->responses()->create(['pharmacy_id' => $pharmacy->id, 'kind' => 'partial', 'total' => 3000, 'answer_seconds' => 60, 'lines' => [
                    ['n' => 'Amoxicilline', 'q' => 2, 'available' => true, 'unit_price' => 1500, 'equivalent' => null],
                    ['n' => 'Paracétamol', 'q' => 1, 'available' => false, 'unit_price' => null, 'equivalent' => null],
                ]]);
            }
        }

        return $search;
    }

    private function patient(string $phone, string $id, int $wallet): Client
    {
        return Client::create(['public_id' => $id, 'phone' => $phone, 'nom' => 'Kouassi', 'prenoms' => 'Aya', 'wallet' => $wallet])->refresh();
    }

    private function pharmacy(string $code): Pharmacy
    {
        $pharmacy = Pharmacy::create(['code' => $code, 'name' => $code, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active', 'lat' => 5.35, 'lng' => -4.0])->refresh();
        $pharmacy->users()->create(['name' => "Dr {$code}", 'phone' => '01000'.substr($code, -4).'0', 'role' => 'titulaire', 'rights' => []]);

        return $pharmacy;
    }

    private function as(Client|Pharmacy|PharmacyUser $account): static
    {
        $this->app['auth']->forgetGuards();
        $account = $account instanceof Pharmacy ? $account->titulaireAccount()->sole() : $account;

        return $this->withToken($account->createToken('mobile')->plainTextToken);
    }
}
