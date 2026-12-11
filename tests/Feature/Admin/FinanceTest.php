<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Client;
use App\Models\Pharmacy;
use App\Models\SearchCode;
use App\Services\WalletService;
use App\Support\Plans;
use App\Support\ReservationSettings;
use App\Support\SearchSettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Tarification, paiements, abonnements et trésorerie du back office. */
class FinanceTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/admin';

    private Client $client;

    private Pharmacy $pharmacy;

    private int $n = 0;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-12-15 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0500000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $this->pharmacy = Pharmacy::create(['code' => 'OFF-0001', 'name' => 'Riviera', 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => 'active'])->refresh();
        $this->admin('fin');
    }

    public function test_pricing_is_read_and_changed_for_new_operations(): void
    {
        $this->getJson(self::URL.'/pricing')->assertOk()->assertJsonPath('data.search_price', 100)->assertJsonPath('data.plans.annuel.price', 4000);

        $body = $this->pricing(['search_price' => 150, 'reservation' => ['enabled' => true, 'fee' => 200, 'pharmacy_share' => 40, 'hold_hours' => 6]]);
        $this->putJson(self::URL.'/pricing', $body)->assertOk()->assertJsonPath('data.reservation.fee', 200)->assertJsonPath('data.plans.mensuel.label', 'Mensuel');
        $this->assertSame([150, 200, 40, 600], [SearchSettings::price(), ReservationSettings::all()['fee'], ReservationSettings::all()['pharmacy_share'], Plans::all()['mensuel']['price']]);

        $log = AuditLog::where('action', 'Tarification modifiée')->sole();
        $this->assertEquals(['search_price' => 100, 'reservation.fee' => 100, 'reservation.pharmacy_share' => 30, 'reservation.hold_hours' => 4, 'plans.mensuel.price' => 500], $log->meta['before']);
        $this->assertEquals(['search_price' => 150, 'reservation.fee' => 200, 'reservation.pharmacy_share' => 40, 'reservation.hold_hours' => 6, 'plans.mensuel.price' => 600], $log->meta['after']);

        $this->putJson(self::URL.'/pricing', $this->pricing(['reservation' => ['enabled' => true, 'fee' => 100, 'pharmacy_share' => 120, 'hold_hours' => 4]]))->assertUnprocessable()->assertJsonValidationErrors('reservation.pharmacy_share');
        $this->putJson(self::URL.'/pricing', $this->pricing(['plans' => ['mensuel' => ['price' => 500]]]))->assertUnprocessable()->assertJsonValidationErrors('plans.annuel.price');
    }

    public function test_payments_are_filtered_and_totalled(): void
    {
        $wallet = app(WalletService::class);
        $this->client->update(['wallet' => 5000]);
        $sub = $wallet->pay($this->client, 500, 'subscription', ['plan' => 'mensuel']);
        $this->client->payments()->create(['ref' => 'PAY-1', 'purpose' => 'recharge', 'method' => 'wave', 'amount' => 2000, 'status' => 'success', 'provider_ref' => 'W-77', 'phone' => '0500000001', 'paid_at' => now()]);
        $this->client->payments()->create(['ref' => 'PAY-2', 'purpose' => 'recharge', 'method' => 'orange_money', 'amount' => 1000, 'status' => 'failed', 'failure_reason' => 'Solde insuffisant']);

        $this->getJson(self::URL.'/payments')->assertOk()->assertJsonCount(3, 'data')->assertJsonPath('total_success', 2500);
        $this->getJson(self::URL.'/payments?purpose=recharge')->assertJsonCount(2, 'data')->assertJsonPath('total_success', 2000);
        $this->getJson(self::URL.'/payments?q=W-77')->assertJsonCount(1, 'data');
        $this->getJson(self::URL.'/payments/PAY-2')->assertOk()->assertJsonPath('data.failure_reason', 'Solde insuffisant');
        $this->getJson(self::URL."/payments/{$sub->ref}")->assertOk()->assertJsonPath('data.method', 'wallet')->assertJsonPath('data.subscription', null);
    }

    public function test_subscriptions_are_listed_with_subscribers_by_plan(): void
    {
        $this->client->subscriptions()->create(['plan' => 'annuel', 'price' => 4000, 'starts_at' => '2026-12-01', 'ends_at' => '2027-11-30']);
        $this->client->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => '2026-11-01', 'ends_at' => '2026-11-30']);
        $other = Client::create(['public_id' => 'RP-10002', 'phone' => '0500000002', 'nom' => 'Yao', 'prenoms' => 'Marc']);
        $other->subscriptions()->create(['plan' => 'mensuel', 'price' => 500, 'starts_at' => '2026-12-01', 'ends_at' => '2026-12-20']);

        $this->getJson(self::URL.'/subscriptions')->assertOk()->assertJsonCount(3, 'data')
            ->assertJsonPath('summary.active.annuel.subscribers', 1)->assertJsonPath('summary.active.mensuel.subscribers', 1)
            ->assertJsonPath('summary.month', ['subscriptions' => 3, 'amount' => 5000]);
        $this->getJson(self::URL.'/subscriptions?status=expired')->assertJsonCount(1, 'data')->assertJsonPath('data.0.status', 'expired');
        $this->getJson(self::URL.'/subscriptions?status=ending')->assertJsonCount(1, 'data')->assertJsonPath('data.0.client.id', 'RP-10002');
    }

    public function test_treasury_separates_revenue_recredits_and_pharmacy_shares(): void
    {
        $wallet = app(WalletService::class);
        $this->client->update(['wallet' => 1000]);
        $wallet->debit($this->client, 100, 'search', 'RQ-1');
        $wallet->debit($this->client, 100, 'search', 'RQ-2');
        $wallet->credit($this->client, 100, 'recredit', 'RQ-2');
        $wallet->pay($this->client, 500, 'subscription', ['plan' => 'mensuel']);
        $wallet->credit($this->client, 300, 'recredit', 'Geste commercial', Admin::first());
        $this->client->payments()->create(['ref' => 'PAY-9', 'purpose' => 'recharge', 'method' => 'wave', 'amount' => 2000, 'status' => 'success', 'paid_at' => now()]);

        $this->reservation('picked');
        $this->reservation('expired', confirmed: true);
        $this->reservation('expired', confirmed: false); // jamais confirmée : frais recrédités
        $this->reservation('to_pickup');
        $this->reservation('picked', at: '2026-11-20 10:00:00'); // mois précédent

        $data = $this->getJson(self::URL.'/treasury')->assertOk()->json('data');
        $this->assertSame('2026-12', $data['month']);
        $this->assertSame(['recharges' => 2000, 'direct' => 0], $data['cash_in']);
        $this->assertSame(['searches' => 100, 'subscriptions' => 500, 'reservation_fees' => 140, 'goodwill' => -300, 'total' => 440], $data['revenue']);
        $this->assertSame(100, $data['details']['fees_pending']);
        $this->assertSame(['total' => 60, 'by_pharmacy' => [['code' => 'OFF-0001', 'name' => 'Riviera', 'reservations' => 2, 'due' => 60]]], $data['pharmacies_due']);
        $this->assertSame(700, $data['wallets_balance']); // 1 000 - 2 recherches + recrédit - abonnement + geste

        $this->assertSame(30, $this->getJson(self::URL.'/treasury?month=2026-11')->json('data.pharmacies_due.total'));
    }

    public function test_access_follows_the_role(): void
    {
        $this->getJson(self::URL.'/subscriptions')->assertOk();
        $this->admin('support');
        $this->getJson(self::URL.'/subscriptions')->assertOk();
        $this->getJson(self::URL.'/payments')->assertForbidden();
        $this->getJson(self::URL.'/treasury')->assertForbidden();
        $this->admin('lecture');
        $this->getJson(self::URL.'/pricing')->assertForbidden();
    }

    private function pricing(array $override): array
    {
        return $override + [
            'search_price' => 100,
            'reservation' => ['enabled' => true, 'fee' => 100, 'pharmacy_share' => 30, 'hold_hours' => 4],
            'plans' => ['mensuel' => ['price' => 600], 'trimestriel' => ['price' => 1250], 'annuel' => ['price' => 4000]],
        ];
    }

    private function reservation(string $status, bool $confirmed = true, string $at = '2026-12-10 10:00:00'): void
    {
        $n = ++$this->n;
        $code = SearchCode::create(['code' => "C{$n}", 'pharmacy_id' => $this->pharmacy->id, 'channel' => 'comptoir', 'client_id' => $this->client->id, 'issued_at' => $at, 'expires_at' => $at]);
        $search = $this->client->searches()->create(['ref' => "RQ-R{$n}", 'search_code_id' => $code->id, 'mode' => 'liste', 'products' => [], 'lat' => 5.3, 'lng' => -4, 'closes_at' => $at]);
        $response = $search->responses()->create(['pharmacy_id' => $this->pharmacy->id, 'kind' => 'all', 'answer_seconds' => 60, 'lines' => []]);
        $this->client->reservations()->create([
            'search_id' => $search->id, 'search_response_id' => $response->id, 'pharmacy_id' => $this->pharmacy->id, 'pickup_code' => "P{$n}",
            'fee' => 100, 'fee_pharmacy' => 30, 'fee_platform' => 70, 'total_counter' => 0, 'paid_at' => $at, 'expires_at' => $at, 'status' => $status,
            'confirmed_at' => $confirmed ? $at : null, 'picked_at' => $status === 'picked' ? $at : null,
        ]);
    }

    private function admin(string $role): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(Admin::firstOrCreate(['email' => "{$role}@example.test"], ['name' => $role, 'role' => $role, 'status' => 'active'])->refresh());
    }
}
