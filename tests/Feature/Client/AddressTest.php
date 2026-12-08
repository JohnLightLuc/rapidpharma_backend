<?php

namespace Tests\Feature\Client;

use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AddressTest extends TestCase
{
    use RefreshDatabase;

    private const URL = '/api/v1/client/me/addresses';

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->client = Client::create(['public_id' => 'RP-10001', 'phone' => '0700000001', 'nom' => 'K', 'prenoms' => 'A'])->refresh();
        Sanctum::actingAs($this->client);
    }

    public function test_there_is_always_exactly_one_default_address(): void
    {
        $this->add('travail')->assertCreated()->assertJsonPath('data.0.is_default', true); // la première
        $this->add('domicile')->assertJsonPath('data.*.is_default', [true, false])->assertJsonPath('data.0.type', 'travail');
        $this->add('autre', ['label' => 'Parents', 'is_default' => true])->assertJsonPath('data.0.label', 'Parents')->assertJsonPath('data.*.is_default', [true, false, false]);
        [$work, $home, $other] = $this->client->addresses()->orderBy('id')->pluck('id')->all();

        $this->deleteJson(self::URL."/{$other}")->assertOk()->assertJsonPath('data.0.id', $home)->assertJsonPath('data.*.is_default', [true, false]); // le domicile prend la suite
        $this->postJson(self::URL."/{$work}/default")->assertOk()->assertJsonPath('data.0.id', $work)->assertJsonPath('data.*.is_default', [true, false]);
        $this->putJson(self::URL."/{$work}", $this->body('travail', ['is_default' => false]))->assertOk()->assertJsonPath('data.0.id', $home)->assertJsonPath('data.*.is_default', [true, false]);
        $this->deleteJson(self::URL."/{$home}");
        $this->putJson(self::URL."/{$work}", $this->body('travail', ['is_default' => false]))->assertJsonPath('data.0.is_default', true); // la seule
        $this->deleteJson(self::URL."/{$work}")->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_update_replaces_the_address_and_its_position(): void
    {
        $id = $this->add('autre', ['label' => 'Parents', 'lat' => 5.34, 'lng' => -4.01, 'info' => 'Portail bleu'])->assertJsonPath('data.0.lat', 5.34)->json('data.0.id');
        $this->putJson(self::URL."/{$id}", $this->body('domicile', ['line' => 'Rue 12', 'label' => 'x']))->assertOk()
            ->assertJsonPath('data.0.line', 'Rue 12')->assertJsonPath('data.0.label', null)->assertJsonPath('data.0.info', null)->assertJsonPath('data.0.lat', null);
    }

    public function test_validation_limit_and_privacy(): void
    {
        $this->postJson(self::URL, [])->assertJsonValidationErrors(['type', 'line', 'commune']);
        $this->add('autre')->assertJsonValidationErrors('label');
        $this->add('domicile', ['lat' => 5.3])->assertJsonValidationErrors('lng');
        $this->add('domicile', ['lat' => 48, 'lng' => 2])->assertJsonValidationErrors(['lat', 'lng']);

        $other = Client::create(['public_id' => 'RP-10002', 'phone' => '0700000002', 'nom' => 'K', 'prenoms' => 'A']);
        $foreign = $other->addresses()->create(['type' => 'domicile', 'line' => 'x', 'commune' => 'Cocody', 'is_default' => true]);
        $this->putJson(self::URL."/{$foreign->id}", $this->body('travail'))->assertNotFound();
        $this->postJson(self::URL."/{$foreign->id}/default")->assertNotFound();
        $this->deleteJson(self::URL."/{$foreign->id}")->assertNotFound();

        $this->client->addresses()->createMany(array_fill(0, 20, ['type' => 'domicile', 'line' => 'x', 'commune' => 'Cocody']));
        $this->add('domicile')->assertConflict()->assertJsonPath('error', 'too_many_addresses');
        $this->assertTrue($foreign->fresh()->is_default);
    }

    private function add(string $type, array $data = []): TestResponse
    {
        return $this->postJson(self::URL, $this->body($type, $data));
    }

    private function body(string $type, array $data = []): array
    {
        return $data + ['type' => $type, 'line' => 'Rue des Jardins', 'commune' => 'Yopougon'];
    }
}
