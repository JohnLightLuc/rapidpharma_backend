<?php

namespace Tests\Feature\Pharmacy;

use App\Models\Pharmacy;
use App\Models\PharmacyUser;
use App\Sms\SmsSender;
use App\Support\SignupToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Tests\FakeSms;
use Tests\TestCase;

class SignupTest extends TestCase
{
    use RefreshDatabase;

    private const PHONE = '0758171619';

    private FakeSms $sms;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake();
        $this->freezeSecond();
        $this->app->instance(SmsSender::class, $this->sms = new FakeSms);
    }

    public function test_titulaire_verifies_the_phone_submits_and_follows_the_application(): void
    {
        $this->getJson('/api/v1/pharmacy/signup/options')->assertOk()->assertJsonPath('data.villes.0', 'Abidjan');
        $this->postJson('/api/v1/pharmacy/signup/code', ['phone' => '07 58 17 16 19'])->assertOk()->assertJsonPath('data.phone', self::PHONE);
        $token = $this->postJson('/api/v1/pharmacy/signup/verify', ['phone' => self::PHONE, 'code' => $this->sms->lastCode()])->assertOk()->json('data.signup_token');

        $access = $this->submit(['signup_token' => $token])->assertCreated()
            ->assertJsonPath('data.member.role', 'titulaire')
            ->assertJsonPath('data.member.phone', self::PHONE)
            ->assertJsonPath('data.member.pharmacy.status', 'pending')
            ->json('data.token');

        $this->withToken($access)->getJson('/api/v1/pharmacy/application')->assertOk()
            ->assertJsonPath('data.agrement', '2019-0457/MSHP')
            ->assertJsonPath('data.phone', '2723451208')
            ->assertJsonPath('data.commune', 'Yopougon')
            ->assertJsonPath('data.lat', 5.339)
            ->assertJsonCount(3, 'data.documents')
            ->assertJsonPath('data.documents.0', ['type' => 'carte_ordre', 'check' => 'pending', 'note' => null, 'sent' => true]);

        $this->assertMatchesRegularExpression('/^OFF-\d{4}$/', Pharmacy::sole()->code);
        $this->assertNotNull(Pharmacy::sole()->terms_accepted_at);
        $this->assertCount(3, Storage::allFiles('kyc'));
    }

    public function test_signup_requires_a_verified_phone(): void
    {
        $this->submit(['signup_token' => 'faux'])->assertUnprocessable()->assertJsonPath('error', 'signup_expired');
        $this->submit(['signup_token' => SignupToken::make('client', self::PHONE)])->assertUnprocessable()->assertJsonPath('error', 'signup_expired');
        $old = SignupToken::make('pharmacy', self::PHONE);
        $this->travel(121)->minutes();
        $this->submit(['signup_token' => $old])->assertJsonPath('error', 'signup_expired');
        $this->assertDatabaseCount('pharmacies', 0);
        $this->assertCount(0, Storage::allFiles());
    }

    public function test_known_phone_is_sent_to_login(): void
    {
        $this->submit()->assertCreated();
        $this->submit(['titulaire_email' => null])->assertConflict()->assertJsonPath('error', 'already_registered');
        $this->assertDatabaseCount('pharmacies', 1);
        $this->assertCount(3, Storage::allFiles());

        $this->postJson('/api/v1/pharmacy/signup/code', ['phone' => self::PHONE])->assertOk();
        $this->postJson('/api/v1/pharmacy/signup/verify', ['phone' => self::PHONE, 'code' => $this->sms->lastCode()])->assertConflict();
    }

    public function test_every_step_is_validated(): void
    {
        $this->postJson('/api/v1/pharmacy/signup', [])->assertJsonValidationErrors(['name', 'agrement', 'ville', 'quartier', 'phone', 'email', 'lat', 'lng', 'titulaire', 'titulaire_ordre', 'autorisation', 'carte_ordre', 'facade', 'terms', 'signup_token']);
        $this->submit(['commune' => null])->assertJsonValidationErrors('commune');
        $this->submit(['lat' => 48.85, 'lng' => 2.35])->assertJsonValidationErrors(['lat' => 'Côte d\'Ivoire', 'lng']);
        $this->submit(['facade' => UploadedFile::fake()->create('facade.pdf', 10, 'application/pdf')])->assertJsonValidationErrors('facade');
        file_put_contents($script = tempnam(sys_get_temp_dir(), 'rp'), '<?php echo 1;'); // vrai fichier : son type est lu dans son contenu
        $this->submit(['autorisation' => new UploadedFile($script, 'a.pdf', 'application/pdf', null, true)])->assertJsonValidationErrors('autorisation');
        unlink($script);
        $this->submit(['terms' => '0'])->assertJsonValidationErrors('terms');
        $this->assertCount(0, Storage::allFiles());
    }

    public function test_outside_abidjan_the_city_is_the_commune(): void
    {
        $this->submit(['ville' => 'Bouaké', 'commune' => 'Cocody'])->assertCreated();
        $this->assertSame(['Bouaké', 'Bouaké'], array_values(Pharmacy::sole()->only('ville', 'commune')));
    }

    public function test_status_and_rights_cannot_be_forced(): void
    {
        $this->submit(['status' => 'active', 'validated_at' => '2026-01-01', 'code' => 'OFF-1'])->assertCreated()->assertJsonPath('data.member.pharmacy.status', 'pending');
        $this->assertNull(Pharmacy::sole()->validated_at);
    }

    public function test_only_a_validated_pharmacy_blocks_its_authorization_number(): void
    {
        $this->submit()->assertCreated();
        $second = ['signup_token' => SignupToken::make('pharmacy', '0500000001'), 'titulaire_email' => null, 'agrement' => '2019-0457/mshp'];
        Pharmacy::sole()->update(['status' => 'active']);
        $this->submit($second)->assertJsonValidationErrors(['agrement' => 'déjà inscrite']);
        Pharmacy::sole()->update(['status' => 'pending']);
        $this->submit($second)->assertCreated();
    }

    public function test_titulaire_email_must_be_unique(): void
    {
        $this->submit()->assertCreated();
        $this->submit(['signup_token' => SignupToken::make('pharmacy', '0500000001'), 'titulaire_email' => 'KONE@example.test'])->assertJsonValidationErrors('titulaire_email');
    }

    public function test_requested_complement_sends_the_application_back_to_review(): void
    {
        $titulaire = $this->application('more', ['facade' => 'ko', 'autorisation' => 'ok']);
        $old = $titulaire->pharmacy->documents()->pluck('path', 'type');

        $this->complete($titulaire, ['quartier' => 'Selmer'])->assertUnprocessable()->assertJsonPath('error', 'documents_missing')->assertJsonPath('documents', ['facade']);
        $this->complete($titulaire, [])->assertUnprocessable()->assertJsonPath('error', 'nothing_sent');

        $this->complete($titulaire, ['facade' => UploadedFile::fake()->image('f.jpg'), 'titulaire' => 'Dr Koné Ibrahim'])->assertOk()
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.review_note', null)->assertJsonPath('data.quartier', 'Siporex');

        $this->assertSame(['autorisation' => 'ok', 'carte_ordre' => 'pending', 'facade' => 'pending'], $titulaire->pharmacy->documents()->pluck('check', 'type')->sortKeys()->all());
        $this->assertSame('Dr Koné Ibrahim', $titulaire->fresh()->name);
        $this->assertSame('kone@example.test', $titulaire->fresh()->email);
        Storage::assertMissing($old['facade']);
        Storage::assertExists($old['autorisation']);
        $this->assertCount(3, Storage::allFiles());
    }

    public function test_a_requested_piece_and_the_rccm_number_are_sent_with_the_complement(): void
    {
        $titulaire = $this->application('more');
        $titulaire->pharmacy->documents()->create(['type' => 'rccm', 'path' => null, 'check' => 'ko', 'note' => 'Extrait de moins de 3 mois']);
        $this->complete($titulaire, ['rccm' => ' ci-abj-2019-b-11872 '])->assertUnprocessable()->assertJsonPath('documents', ['rccm']);

        $this->complete($titulaire, ['rccm' => ' ci-abj-2019-b-11872 ', 'rccm_document' => UploadedFile::fake()->image('r.jpg'), 'identite' => UploadedFile::fake()->image('i.jpg')])->assertOk()
            ->assertJsonPath('data.rccm', 'CI-ABJ-2019-B-11872')
            ->assertJsonPath('data.documents.*.type', ['identite', 'carte_ordre', 'autorisation', 'rccm', 'facade'])
            ->assertJsonPath('data.documents.3', ['type' => 'rccm', 'check' => 'pending', 'note' => null, 'sent' => true]);
    }

    public function test_application_is_locked_unless_a_complement_is_requested(): void
    {
        foreach (['pending', 'active', 'rejected', 'suspended'] as $status) {
            $titulaire = $this->application($status);
            $this->complete($titulaire, ['facade' => UploadedFile::fake()->image('f.jpg')])->assertConflict()->assertJsonPath('error', 'application_locked');
            $this->assertSame($status, $titulaire->pharmacy->fresh()->status);
        }
        $this->assertCount(3, Storage::allFiles()); // la pièce refusée n'est pas conservée
    }

    public function test_assistant_cannot_complete_the_application(): void
    {
        $assistant = $this->application('more')->pharmacy->users()->create(['name' => 'Yao', 'phone' => '0500000009', 'rights' => ['agr']])->refresh();
        $this->complete($assistant, ['quartier' => 'X'])->assertForbidden()->assertJsonPath('error', 'titulaire_only');
    }

    private function submit(array $changes = []): TestResponse
    {
        return $this->post('/api/v1/pharmacy/signup', [...[
            'signup_token' => SignupToken::make('pharmacy', self::PHONE),
            'name' => 'Pharmacie Les Flamboyants', 'agrement' => ' 2019-0457/mshp ', 'ville' => 'Abidjan', 'commune' => 'Yopougon', 'quartier' => 'Siporex',
            'phone' => '27 23 45 12 08', 'email' => 'contact@example.test', 'lat' => '5.339', 'lng' => '-4.079',
            'titulaire' => 'Dr Koné Aminata', 'titulaire_ordre' => 'CI-ONP-1284', 'titulaire_email' => 'kone@example.test',
            'autorisation' => UploadedFile::fake()->createWithContent('a.pdf', "%PDF-1.4\n%%EOF"),
            'carte_ordre' => UploadedFile::fake()->image('c.png'),
            'facade' => UploadedFile::fake()->image('f.jpg'),
            'terms' => '1',
        ], ...$changes]);
    }

    private function application(string $status, array $checks = []): PharmacyUser
    {
        if (! PharmacyUser::exists()) {
            $this->submit()->assertCreated();
        }
        $titulaire = PharmacyUser::where('role', 'titulaire')->sole();
        $titulaire->pharmacy->update(['status' => $status, 'review_note' => 'Façade floue']);
        foreach ($checks as $type => $check) {
            $titulaire->pharmacy->documents()->where('type', $type)->update(['check' => $check]);
        }

        return $titulaire;
    }

    private function complete(PharmacyUser $member, array $body): TestResponse
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($member->createToken('mobile')->plainTextToken)->post('/api/v1/pharmacy/application', $body);
    }
}
