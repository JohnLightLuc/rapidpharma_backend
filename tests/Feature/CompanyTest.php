<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Support\CompanySettings;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/** Informations de l'entreprise : lues sans compte par les applications, réglées dans le back office. */
class CompanyTest extends TestCase
{
    use RefreshDatabase;

    public function test_valeurs_par_defaut_sans_compte(): void
    {
        config(['rapidpharma.landing_url' => 'https://rapid-pharma.adjemin.com']);

        $this->getJson('/api/v1/public/company')->assertOk()
            ->assertJsonPath('data.name', 'RapidPharma')
            ->assertJsonPath('data.company.legal_name', 'SKATCHI SARL')
            ->assertJsonPath('data.contact.email', 'contact@rapidpharma.ci')
            ->assertJsonPath('data.contact.phone', null)
            ->assertJsonPath('data.apps.client', ['ios' => null, 'android' => null])
            ->assertJsonPath('data.legal', [
                'terms_url' => 'https://rapid-pharma.adjemin.com/mentions-legales#cgu',
                'privacy_url' => 'https://rapid-pharma.adjemin.com/mentions-legales#confidentialite',
                'legal_url' => 'https://rapid-pharma.adjemin.com/mentions-legales',
                'terms_version' => '2026-12-01',
            ]);
    }

    public function test_le_back_office_modifie_et_le_journal_garde_les_changements(): void
    {
        $this->admin('tech');
        $this->getJson('/api/v1/admin/company')->assertOk()->assertJsonPath('data.values.email', 'contact@rapidpharma.ci')->assertJsonPath('data.updated_at', null);

        $values = ['phone' => '+225 07 00 00 00 00', 'whatsapp' => '+2250700000000', 'facebook' => 'https://facebook.com/rapidpharma', 'terms_version' => '2027-01-15'] + CompanySettings::values();
        $this->putJson('/api/v1/admin/company', ['phone' => 'abc', 'facebook' => 'http://x.ci', 'terms_version' => '15/01/2027'] + $values)
            ->assertUnprocessable()->assertJsonValidationErrors(['phone', 'facebook', 'terms_version']);
        $this->putJson('/api/v1/admin/company', $values)->assertOk()
            ->assertJsonPath('data.values.phone', '+225 07 00 00 00 00')
            ->assertJsonPath('data.defaults.terms_version', '2026-12-01');

        $this->getJson('/api/v1/public/company')
            ->assertJsonPath('data.contact.whatsapp', '+2250700000000')
            ->assertJsonPath('data.social.facebook', 'https://facebook.com/rapidpharma')
            ->assertJsonPath('data.legal.terms_version', '2027-01-15');
        $this->assertDatabaseHas('audit_logs', ['action' => "Informations de l'entreprise modifiées, nouvelle version des CGU"]);

        $this->putJson('/api/v1/admin/company', $values)->assertOk();
        $this->assertDatabaseCount('audit_logs', 1); // rien de changé, rien au journal
    }

    public function test_acces_selon_le_role(): void
    {
        $this->admin('lecture');
        $this->getJson('/api/v1/admin/company')->assertForbidden();
        $this->putJson('/api/v1/admin/company', [])->assertForbidden();
    }

    private function admin(string $role): void
    {
        $this->app['auth']->forgetGuards();
        Sanctum::actingAs(Admin::firstOrCreate(['email' => "{$role}@example.test"], ['name' => $role, 'role' => $role, 'status' => 'active'])->refresh());
    }
}
