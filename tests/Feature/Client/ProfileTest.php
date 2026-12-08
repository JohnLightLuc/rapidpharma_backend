<?php

namespace Tests\Feature\Client;

use App\Models\Client;
use App\Models\Organisme;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ProfileTest extends TestCase
{
    use RefreshDatabase;

    private Client $client;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->client = Client::create(['public_id' => 'RP-48213', 'phone' => '0708123456', 'nom' => 'Kouadio', 'prenoms' => 'Aya', 'email' => 'aya@example.test'])->refresh();
        Sanctum::actingAs($this->client);
    }

    public function test_only_sent_fields_are_updated(): void
    {
        $this->patchJson('/api/v1/client/me', ['prenoms' => 'Aya Marie', 'email' => null, 'notify_health' => false])
            ->assertOk()
            ->assertJsonPath('data.prenoms', 'Aya Marie')
            ->assertJsonPath('data.nom', 'Kouadio')
            ->assertJsonPath('data.email', null)
            ->assertJsonPath('data.notify_health', false)
            ->assertJsonPath('data.notify_searches', true);
    }

    public function test_name_cannot_be_emptied_and_protected_fields_do_not_change(): void
    {
        $this->patchJson('/api/v1/client/me', ['nom' => ''])->assertJsonValidationErrors('nom');
        $this->patchJson('/api/v1/client/me', ['wallet' => 5000, 'phone' => '0500000000', 'status' => 'suspended', 'public_id' => 'RP-1'])->assertOk();
        $this->assertEquals([0, '0708123456', 'active', 'RP-48213'], array_values($this->client->fresh()->only('wallet', 'phone', 'status', 'public_id')));
    }

    public function test_avatar_is_cropped_replaced_and_removed(): void
    {
        $url = $this->postJson('/api/v1/client/me/avatar', ['avatar' => UploadedFile::fake()->image('moi.png', 900, 600)])->assertOk()->json('data.avatar_url');
        $this->assertNotNull($url);
        $first = $this->client->fresh()->avatar_path;
        [$width, $height, $type] = getimagesizefromstring(Storage::get($first));
        $this->assertSame([512, 512, IMAGETYPE_JPEG], [$width, $height, $type]);

        $this->postJson('/api/v1/client/me/avatar', ['avatar' => UploadedFile::fake()->image('moi.jpg', 300, 300)])->assertOk();
        Storage::assertMissing($first);
        $this->assertCount(1, Storage::allFiles());

        $this->deleteJson('/api/v1/client/me/avatar')->assertOk()->assertJsonPath('data.avatar_url', null);
        $this->assertCount(0, Storage::allFiles());
    }

    public function test_avatar_must_be_a_reasonable_image(): void
    {
        $files = [
            UploadedFile::fake()->create('cv.pdf', 10, 'application/pdf'),
            UploadedFile::fake()->createWithContent('x.jpg', '<?php echo 1;'),
            UploadedFile::fake()->image('trop-petite.png', 20, 20),
            UploadedFile::fake()->image('lourde.png', 100, 100)->size(6000),
        ];
        foreach ($files as $file) {
            $this->postJson('/api/v1/client/me/avatar', ['avatar' => $file])->assertJsonValidationErrors('avatar');
        }
        $this->assertNull($this->client->fresh()->avatar_path);
    }

    public function test_organismes_list_hides_merged_and_rejected_ones(): void
    {
        $this->organisme('MUGEFCI');
        $this->organisme('AJOUTÉE', 'new');
        foreach (['merged', 'rejected', 'off'] as $status) {
            $this->organisme($status, $status);
        }
        $this->getJson('/api/v1/organismes')->assertOk()->assertJsonCount(2, 'data')->assertJsonPath('data.1.name', 'MUGEFCI');
    }

    public function test_patient_chooses_and_clears_insurances(): void
    {
        $ids = [$this->organisme('MCI')->id, $this->organisme('NSIA')->id];
        $this->putJson('/api/v1/client/me/organismes', ['organismes' => $ids])->assertOk()->assertJsonCount(2, 'data.organismes');
        $this->putJson('/api/v1/client/me/organismes', ['organismes' => [$this->organisme('X', 'rejected')->id]])->assertJsonValidationErrors('organismes.0');
        $this->putJson('/api/v1/client/me/organismes', [])->assertJsonValidationErrors('organismes'); // un oubli n'efface rien
        $this->putJson('/api/v1/client/me/organismes', ['organismes' => []])->assertOk()->assertJsonCount(0, 'data.organismes');
    }

    public function test_patient_adds_a_missing_insurance_without_duplicates(): void
    {
        $this->postJson('/api/v1/client/me/organismes', ['name' => ' mutuelle   élite '])->assertCreated()->assertJsonPath('data.name', 'MUTUELLE ÉLITE');
        $this->postJson('/api/v1/client/me/organismes', ['name' => 'Mutuelle Élite'])->assertOk();
        $this->assertDatabaseCount('organismes', 1);
        $this->assertDatabaseHas('organismes', ['status' => 'new', 'declared_by_type' => 'client', 'declared_by_id' => $this->client->id]);
        $this->assertSame(1, $this->client->organismes()->count());
    }

    public function test_merged_insurance_leads_to_the_kept_one_and_rejected_is_refused(): void
    {
        $kept = $this->organisme('ALLIANZ');
        $this->organisme('ALLIANZ CI', 'merged')->update(['merged_into' => $kept->id]);
        $this->organisme('FAUSSE', 'rejected');

        $this->postJson('/api/v1/client/me/organismes', ['name' => 'Allianz CI'])->assertOk()->assertJsonPath('data.id', $kept->id);
        $this->postJson('/api/v1/client/me/organismes', ['name' => 'fausse'])->assertUnprocessable()->assertJsonPath('error', 'organisme_unavailable');
    }

    private function organisme(string $name, string $status = 'ok'): Organisme
    {
        return Organisme::create(['name' => $name, 'type' => 'assurance', 'status' => $status]);
    }
}
