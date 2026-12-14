<?php

namespace Tests\Feature;

use App\Jobs\SendPushNotification;
use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\BoxDeposit;
use App\Models\CabinetItem;
use App\Models\Client;
use App\Models\CollectionBox;
use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** De la création d'une box à sa collecte. */
class BoxTest extends TestCase
{
    use RefreshDatabase;

    private const CLIENT = '/api/v1/client/health';

    private const PRO = '/api/v1/pharmacy/box';

    private const ADMIN = '/api/v1/admin/boxes';

    private Client $client;

    private Admin $admin;

    private Pharmacy $pharmacy;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->travelTo('2026-12-08 10:00:00');
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'Kouassi', 'prenoms' => 'Aya'])->refresh();
        $this->client->subscriptions()->create(['plan' => 'annuel', 'price' => 4000, 'starts_at' => '2026-12-01', 'ends_at' => '2027-11-30']);
        $this->admin = Admin::create(['name' => 'Fanta', 'email' => 'f@example.test', 'role' => 'ref', 'status' => 'active'])->refresh();
        $this->pharmacy = $this->pharmacy('OFF-0141', 5.35);
    }

    public function test_back_office_creates_one_box_per_active_pharmacy(): void
    {
        $create = fn (array $data = []) => $this->as($this->admin)->postJson(self::ADMIN, $data + ['pharmacy' => 'OFF-0141', 'description' => 'Box verte, à l\'entrée']);
        $create()->assertCreated()->assertJsonPath('data.code', 'BX-0141')->assertJsonPath('data.qr', 'RAPIDPHARMA-BOX-BX-0141')->assertJsonPath('data.capacity', 40)->assertJsonPath('data.status', 'active')->assertJsonPath('data.pharmacy.code', 'OFF-0141');
        $create()->assertConflict()->assertJsonPath('error', 'box_exists');
        $this->pharmacy('OFF-0200', 5.36, 'suspended');
        $create(['pharmacy' => 'OFF-0200'])->assertUnprocessable()->assertJsonPath('error', 'pharmacy_unavailable');
        $create(['description' => 'court'])->assertJsonValidationErrors('description');

        $this->patchJson(self::ADMIN.'/BX-0141', ['status' => 'inactive'])->assertOk()->assertJsonPath('data.status', 'inactive');
        $this->assertNotNull($this->postJson(self::ADMIN.'/BX-0141/photo', ['photo' => UploadedFile::fake()->image('b.jpg', 300, 300)])->assertOk()->json('data.photo_url'));
        $this->getJson(self::ADMIN)->assertJsonPath('counts', ['total' => 1, 'active' => 0, 'inactive' => 1, 'to_empty' => 0]);
        $this->assertSame(['Box créée', 'Box modifiée', 'Photo de la box modifiée'], AuditLog::orderBy('id')->pluck('action')->all());

        $this->admin->update(['role' => 'support']);
        $this->as($this->admin->fresh())->getJson(self::ADMIN)->assertForbidden();
    }

    public function test_nearest_box_is_open_and_not_full(): void
    {
        $this->as($this->client)->getJson(self::CLIENT.'/boxes/nearest')->assertUnprocessable()->assertJsonPath('error', 'position_missing');
        $this->client->addresses()->create(['type' => 'domicile', 'line' => 'Rue 1', 'commune' => 'Cocody', 'lat' => 5.34, 'lng' => -4.0, 'is_default' => true]);
        $this->getJson(self::CLIENT.'/boxes/nearest')->assertNotFound()->assertJsonPath('error', 'no_box');

        $near = $this->box($this->pharmacy);
        $this->box($this->pharmacy('OFF-0200', 5.40));
        $this->box($this->pharmacy('OFF-0300', 5.34, 'suspended'));
        $this->getJson(self::CLIENT.'/boxes/nearest')->assertOk()->assertJsonPath('data.code', 'BX-0141')->assertJsonPath('data.distance_km', 1.1)->assertJsonPath('data.from.line', 'Rue 1');
        $this->getJson(self::CLIENT.'/boxes/nearest?lat=5.41&lng=-4')->assertJsonPath('data.code', 'BX-0200')->assertJsonPath('data.from', null);
        $near->update(['fill' => 40]);
        $this->getJson(self::CLIENT.'/boxes/nearest')->assertJsonPath('data.code', 'BX-0200');
    }

    public function test_deposit_moves_expired_products_from_the_cabinet_to_the_box(): void
    {
        $box = $this->box($this->pharmacy);
        Storage::put('health/p.jpg', 'x');
        $expired = $this->item('2026-11-30', ['photo_path' => 'health/p.jpg', 'dosage' => '1', 'dosage_unit' => 'g', 'quantity' => 3]);
        $soon = $this->item('2026-12-31');
        $fine = $this->item('2027-12-31');

        $this->as($this->client)->postJson(self::CLIENT.'/boxes/scan', ['qr' => 'RAPIDPHARMA-BOX-BX-0141'])->assertOk()->assertJsonPath('data.pharmacy.name', 'OFF-0141');
        $this->postJson(self::CLIENT.'/boxes/scan', ['qr' => 'https://exemple.test'])->assertNotFound()->assertJsonPath('error', 'box_unknown');
        $this->deposit([$expired->id, $fine->id])->assertUnprocessable()->assertJsonPath('error', 'item_not_expired')->assertJsonPath('item', $fine->id);
        $this->assertSame([3, 0, 0], [CabinetItem::count(), BoxDeposit::count(), $box->fresh()->fill]);

        $this->deposit([$expired->id, $soon->id])->assertCreated()->assertJsonPath('data.products', ['Sirop 1 g', 'Sirop']);
        $this->deposit([$expired->id])->assertConflict()->assertJsonPath('error', 'items_missing');
        $this->assertSame([1, 1, 2], [CabinetItem::count(), BoxDeposit::count(), $box->fresh()->fill]);
        Storage::assertMissing('health/p.jpg');
    }

    public function test_closed_box_and_someone_elses_products_are_refused(): void
    {
        $box = $this->box($this->pharmacy);
        $item = $this->item('2026-11-30');
        $other = Client::create(['public_id' => 'RP-10002', 'phone' => '0700000002', 'nom' => 'B', 'prenoms' => 'B']);
        $foreign = $other->cabinetItems()->create(['name' => 'x', 'form' => 'Sirop', 'expires_on' => '2026-11-30']);
        $this->as($this->client);
        $this->deposit([$foreign->id])->assertConflict();
        $this->deposit([])->assertJsonValidationErrors('items');
        $box->update(['status' => 'inactive']);
        $this->deposit([$item->id])->assertConflict()->assertJsonPath('error', 'box_inactive');
        $this->client->subscriptions()->update(['plan' => 'mensuel']);
        $this->deposit([$item->id])->assertForbidden();
        $this->assertSame(2, CabinetItem::count());
    }

    public function test_pharmacy_follows_and_empties_its_box(): void
    {
        $this->as($this->member())->getJson(self::PRO)->assertOk()->assertExactJson(['data' => null]);
        $this->postJson(self::PRO.'/collect')->assertNotFound();
        $this->box($this->pharmacy, 33);
        $this->as($this->client);
        $this->deposit([$this->item('2026-11-30')->id])->assertCreated();

        $this->as($this->member())->getJson(self::PRO)->assertJsonPath('data.fill', 34)->assertJsonPath('data.fill_percent', 85)->assertJsonPath('data.to_empty', true)->assertJsonPath('data.deposits_count', 1);
        $deposits = $this->getJson(self::PRO.'/deposits')->assertOk()->assertJsonPath('data.0.patient', '07 •• •• •• 01')->assertJsonPath('data.0.items.0.state', 'expired');
        $this->assertStringNotContainsString('Aya', $deposits->getContent());

        $this->travel(1)->minutes();
        $this->postJson(self::PRO.'/collect')->assertOk()->assertJsonPath('data.fill', 0)->assertJsonPath('data.deposits_count', 0)->assertJsonPath('data.last_collected_at', '2026-12-08T10:01:00+00:00');
        $this->postJson(self::PRO.'/collect')->assertConflict()->assertJsonPath('error', 'box_empty');
        $this->getJson(self::PRO.'/collections')->assertJsonPath('data.0.items', 34)->assertJsonPath('data.0.by', 'Dr OFF-0141');
        $this->assertDatabaseHas('pharmacy_activity', ['action' => 'Box collectée', 'target' => 'BX-0141']);
    }

    public function test_back_office_collects_without_seeing_patients(): void
    {
        $this->box($this->pharmacy);
        $this->as($this->client);
        $this->deposit([$this->item('2026-11-30')->id]);
        $this->as($this->admin)->getJson(self::ADMIN.'/BX-0141/deposits')->assertOk()->assertJsonCount(1, 'data')->assertJsonMissingPath('data.0.patient');
        $this->postJson(self::ADMIN.'/BX-0141/collect')->assertOk()->assertJsonPath('data.fill', 0);

        CollectionBox::sole()->update(['fill' => 2]);
        $this->as($this->member())->postJson(self::PRO.'/collect')->assertOk();
        $this->member()->delete(); // un membre retiré reste dans l'historique
        $this->as($this->admin)->getJson(self::ADMIN.'/BX-0141/collections')->assertOk()->assertJsonPath('data.*.by', ['Dr OFF-0141', 'RapidPharma']);
    }

    public function test_box_needs_its_right(): void
    {
        $this->box($this->pharmacy);
        $member = $this->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['reply']])->refresh();
        $this->as($member)->getJson(self::PRO)->assertForbidden()->assertJsonPath('right', 'box');
    }

    public function test_team_is_told_about_deposits_and_filling_once(): void
    {
        Queue::fake();
        $this->box($this->pharmacy, 32);
        $owner = $this->member();
        $owner->pushDevices()->create(['token' => 'tok-1', 'platform' => 'android']);
        $boxer = $this->pharmacy->users()->create(['name' => 'Awa', 'phone' => '0500000002', 'rights' => ['box']])->refresh();
        $other = $this->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0500000001', 'rights' => ['reply']])->refresh();
        $types = fn (PharmacyUser $member) => $member->notifications()->orderBy('created_at')->orderBy('id')->pluck('type')->sort()->values()->all();

        $this->as($this->client);
        $this->deposit([$this->item('2026-11-30')->id])->assertCreated(); // 33 / 40 : 83 %
        $this->assertSame(['box.deposit'], $types($owner));
        $deposit = $owner->notifications()->sole();
        $this->assertSame(['title' => 'Nouveau dépôt dans la box', 'body' => 'Un patient a déposé 1 produit périmé. Box remplie à 83 %.', 'box' => 'BX-0141', 'fill_percent' => 83, 'deposit' => BoxDeposit::sole()->id, 'items' => 1], $deposit->data);
        Queue::assertNothingPushed(); // un dépôt reste dans l'application

        $this->deposit([$this->item('2026-11-30')->id, $this->item('2026-11-30')->id])->assertCreated(); // 35 : 88 %
        $this->assertSame(['box.deposit', 'box.deposit', 'box.near_full'], $types($owner));
        $this->assertSame('La box BX-0141 est remplie à 88 %. Pensez à la vider et à remettre les médicaments à votre grossiste.', $owner->notifications()->where('type', 'box.near_full')->sole()->data['body']);
        Queue::assertPushed(SendPushNotification::class, 1);

        $this->deposit([$this->item('2026-11-30')->id])->assertCreated(); // 36 : déjà signalée
        $this->assertSame(1, $owner->notifications()->where('type', 'box.near_full')->count());

        CollectionBox::sole()->update(['fill' => 39]);
        $this->deposit([$this->item('2026-11-30')->id, $this->item('2026-11-30')->id])->assertCreated(); // 41 / 40
        $this->assertSame(1, $owner->notifications()->where('type', 'box.full')->count());
        $this->assertSame(1, $owner->notifications()->where('type', 'box.near_full')->count());
        $this->deposit([$this->item('2026-11-30')->id])->assertCreated(); // encore pleine : pas de nouvelle alerte
        $this->assertSame(1, $owner->notifications()->where('type', 'box.full')->count());

        $this->assertSame($types($owner), $types($boxer));
        $this->assertSame([], $types($other));
    }

    public function test_team_is_told_when_the_box_is_emptied(): void
    {
        $this->box($this->pharmacy, 3);
        $owner = $this->member();
        $boxer = $this->pharmacy->users()->create(['name' => 'Awa', 'phone' => '0500000002', 'rights' => ['box']])->refresh();

        $this->as($boxer)->postJson(self::PRO.'/collect')->assertOk();
        $this->assertSame(0, $boxer->notifications()->count());
        $collected = $owner->notifications()->sole();
        $this->assertSame(['box.collected', 'Box vidée', 'Awa a vidé la box BX-0141 (3 produits).', 'BX-0141', 3], [$collected->type, ...array_values(array_intersect_key($collected->data, array_flip(['title', 'body', 'box', 'items'])))]);

        CollectionBox::sole()->update(['fill' => 1]);
        $this->as($this->admin)->postJson(self::ADMIN.'/BX-0141/collect')->assertOk();
        $this->assertSame('RapidPharma a vidé la box BX-0141 (1 produit).', $boxer->notifications()->sole()->data['body']);
        $this->assertSame(2, $owner->notifications()->count());
    }

    // --- Outils

    private function as(Client|PharmacyUser|Admin $account): static
    {
        Sanctum::actingAs($account);

        return $this;
    }

    private function member(): PharmacyUser
    {
        return $this->pharmacy->users()->where('role', 'titulaire')->sole();
    }

    private function deposit(array $ids): TestResponse
    {
        return $this->postJson(self::CLIENT.'/boxes/deposits', ['qr' => 'RAPIDPHARMA-BOX-BX-0141', 'items' => $ids]);
    }

    private function item(string $expires, array $data = []): CabinetItem
    {
        return $this->client->cabinetItems()->create($data + ['name' => 'Sirop', 'form' => 'Sirop', 'quantity' => 1, 'expires_on' => $expires]);
    }

    private function box(Pharmacy $pharmacy, int $fill = 0): CollectionBox
    {
        $code = 'BX-'.substr($pharmacy->code, 4);

        return $pharmacy->box()->create(['code' => $code, 'qr_payload' => "RAPIDPHARMA-BOX-{$code}", 'capacity' => 40, 'fill' => $fill, 'description' => 'Box verte', 'installed_at' => now()])->refresh();
    }

    private function pharmacy(string $code, float $lat, string $status = 'active'): Pharmacy
    {
        $pharmacy = Pharmacy::create(['code' => $code, 'name' => $code, 'commune' => 'Cocody', 'titulaire' => 'Dr', 'status' => $status, 'lat' => $lat, 'lng' => -4.0])->refresh();
        $pharmacy->users()->create(['name' => "Dr {$code}", 'phone' => '01000'.substr($code, -4).'0', 'role' => 'titulaire', 'rights' => []]);

        return $pharmacy;
    }
}
