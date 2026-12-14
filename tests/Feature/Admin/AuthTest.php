<?php

namespace Tests\Feature\Admin;

use App\Models\Admin;
use App\Models\Client;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class AuthTest extends TestCase
{
    use RefreshDatabase;

    private Admin $super;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeSecond();
        $this->super = $this->admin('super');
    }

    public function test_admin_logs_in_for_twelve_hours(): void
    {
        $this->postJson('/api/v1/admin/auth/code', ['email' => ' SUPER@example.test'])->assertOk();
        $token = $this->postJson('/api/v1/admin/auth/verify', ['email' => 'super@example.test', 'code' => $this->mailed('/\b\d{6}\b/')])->assertOk()
            ->assertJsonPath('data.admin.role', 'super')->assertJsonCount(count(Admin::MODULES), 'data.admin.access')->json('data.token');
        $this->assertDatabaseHas('audit_logs', ['admin_id' => $this->super->id, 'action' => 'Connexion', 'ip' => '127.0.0.1']);

        $this->withToken($token)->getJson('/api/v1/admin/me')->assertOk();
        $this->travel(12)->hours();
        $this->travel(1)->seconds();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/admin/me')->assertUnauthorized();
    }

    public function test_unknown_invited_and_disabled_accounts_receive_nothing(): void
    {
        $this->admin('support', 'invited');
        $this->admin('fin', 'disabled');
        foreach (['inconnu', 'support', 'fin'] as $name) {
            $this->postJson('/api/v1/admin/auth/code', ['email' => "{$name}@example.test"])->assertOk()->assertExactJson(['data' => ['expires_in' => 600, 'resend_in' => 42]]);
            $this->postJson('/api/v1/admin/auth/verify', ['email' => "{$name}@example.test", 'code' => '000000'])->assertUnprocessable()->assertJsonPath('attempts_left', 2);
        }
        $this->assertCount(0, $this->mails());
    }

    public function test_invitation_is_sent_accepted_once_and_expires(): void
    {
        $this->as($this->super)->postJson('/api/v1/admin/admins', ['name' => 'Fanta', 'email' => 'Fanta@Example.test', 'role' => 'ref', 'status' => 'active'])
            ->assertCreated()->assertJsonPath('data.status', 'invited')->assertJsonMissingPath('data.invite_token');
        $first = $this->mailed('#/invitation/(\w{48})#', 1);
        $fanta = Admin::firstWhere('email', 'fanta@example.test');
        $this->assertNotSame($first, $fanta->invite_token);

        $this->as($this->super)->postJson("/api/v1/admin/admins/{$fanta->id}/invitation")->assertOk();
        $second = $this->mailed('#/invitation/(\w{48})#', 1);
        $this->accept($first)->assertUnprocessable()->assertJsonPath('error', 'invitation_invalid');
        $this->accept($second)->assertOk()->assertJsonPath('data.email', 'fanta@example.test');
        $this->assertSame('active', $fanta->fresh()->status);
        $this->accept($second)->assertUnprocessable();

        $this->as($this->super)->postJson('/api/v1/admin/admins', ['name' => 'Yves', 'email' => 'yves@example.test', 'role' => 'support'])->assertCreated();
        $this->travel(49)->hours();
        $this->accept($this->mailed('#/invitation/(\w{48})#', 1))->assertUnprocessable();
    }

    public function test_role_and_status_changes(): void
    {
        $yves = $this->admin('support');
        $yves->createToken('x');
        $url = "/api/v1/admin/admins/{$yves->id}";
        $this->as($this->super)->patchJson($url, ['role' => 'fin'])->assertOk()->assertJsonPath('data.role', 'fin')->assertJsonPath('data.access.treso', 'w');
        $this->as($this->super)->patchJson($url, ['role' => 'roi'])->assertJsonValidationErrors('role');
        $this->as($this->super)->patchJson($url, ['status' => 'disabled'])->assertOk();
        $this->assertSame(0, $yves->tokens()->count());
        $this->as($this->super)->patchJson($url, ['status' => 'active'])->assertOk();
        $this->assertSame(['Rôle modifié', 'Compte désactivé', 'Compte réactivé'], $this->super->auditLogs()->orderBy('id')->pluck('action')->all());

        $this->as($this->super)->patchJson("/api/v1/admin/admins/{$this->super->id}", ['role' => 'fin'])->assertUnprocessable()->assertJsonPath('error', 'own_account');
        $invited = $this->admin('ref', 'invited');
        $this->as($this->super)->patchJson("/api/v1/admin/admins/{$invited->id}", ['status' => 'active'])->assertConflict();
    }

    public function test_access_follows_the_role(): void
    {
        $routes = ['admins' => '/api/v1/admin/admins', 'kyc' => '/api/v1/admin/applications', 'journal' => '/api/v1/admin/journal'];
        $expected = ['super' => [200, 200, 200], 'ref' => [403, 200, 403], 'lecture' => [403, 200, 403], 'support' => [403, 403, 403], 'tech' => [200, 403, 200]];
        foreach ($expected as $role => $statuses) {
            $admin = $role === 'super' ? $this->super : $this->admin($role);
            $this->assertSame($statuses, array_values(array_map(fn ($url) => $this->as($admin)->getJson($url)->status(), $routes)), $role);
        }
        $this->as(Admin::firstWhere('role', 'tech'))->postJson('/api/v1/admin/admins', [])->assertForbidden()->assertJsonPath('error', 'role_forbidden');
    }

    public function test_disabled_admins_and_other_accounts_are_refused(): void
    {
        $this->as($this->admin('fin', 'disabled'))->getJson('/api/v1/admin/me')->assertForbidden()->assertJsonPath('error', 'account_disabled');
        $client = Client::create(['public_id' => 'RP-1', 'phone' => '0700000001', 'nom' => 'K', 'prenoms' => 'A']);
        $this->as($client)->getJson('/api/v1/admin/applications')->assertForbidden()->assertJsonPath('error', 'wrong_account');
        $this->app['auth']->forgetGuards();
        $this->withToken('')->getJson('/api/v1/admin/applications')->assertUnauthorized();
    }

    public function test_journal_can_be_searched(): void
    {
        $this->super->audit('Dossier validé', 'OFF-0102');
        $this->super->audit('Connexion');
        $this->as($this->super)->getJson('/api/v1/admin/journal?q=0102')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.admin', $this->super->name);
        $this->as($this->super)->getJson('/api/v1/admin/journal?q=%25')->assertJsonCount(0, 'data');
        $this->as($this->super)->getJson('/api/v1/admin/journal?q='.urlencode($this->super->name))->assertJsonCount(2, 'data')->assertJsonPath('data.0.action', 'Connexion');
    }

    public function test_invitation_carries_a_welcome_message(): void
    {
        $this->as($this->super)->postJson('/api/v1/admin/admins', ['name' => 'Awa', 'email' => 'awa@example.test', 'role' => 'support', 'message' => str_repeat('x', 501)])->assertJsonValidationErrors('message');
        $this->as($this->super)->postJson('/api/v1/admin/admins', ['name' => 'Awa', 'email' => 'awa@example.test', 'role' => 'support', 'message' => 'Bienvenue dans l’équipe support !'])->assertCreated();
        $this->assertSame('Bienvenue dans l’équipe support !', $this->mailed('#(Bienvenue dans l’équipe support !)#u', 1));
    }

    public function test_first_super_admin_is_created_from_the_console(): void
    {
        $this->artisan('admin:create', ['name' => 'Aïcha', 'email' => 'Aicha@example.test'])->assertSuccessful();
        $this->artisan('admin:create', ['name' => 'Aïcha', 'email' => 'aicha@example.test'])->assertFailed();
        $this->assertTrue(Admin::firstWhere('email', 'aicha@example.test')->canWrite('admins'));
    }

    private function admin(string $role, string $status = 'active'): Admin
    {
        return Admin::create(['name' => ucfirst($role), 'email' => "{$role}@example.test", 'role' => $role, 'status' => $status])->refresh();
    }

    private function as(Admin|Client $account): static
    {
        $this->app['auth']->forgetGuards();

        return $this->withToken($account->createToken('test')->plainTextToken);
    }

    private function accept(string $token): TestResponse
    {
        return $this->postJson('/api/v1/admin/auth/invitation', ['token' => $token]);
    }

    private function mails()
    {
        return Mail::mailer('array')->getSymfonyTransport()->messages();
    }

    private function mailed(string $pattern, int $group = 0): string
    {
        preg_match($pattern, $this->mails()->last()->getOriginalMessage()->getTextBody(), $m);

        return $m[$group];
    }
}
