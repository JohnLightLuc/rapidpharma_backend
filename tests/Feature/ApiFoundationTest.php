<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ApiFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_status_is_public(): void
    {
        $this->get('/api/v1/status')->assertOk()->assertJsonPath('data.version', 'v1');
    }

    public function test_root_redirects_to_status(): void
    {
        $this->get('/')->assertRedirect('/api/v1/status');
    }

    public function test_unknown_route_returns_json_404(): void
    {
        $this->get('/api/v1/inconnue')->assertNotFound()->assertHeader('Content-Type', 'application/json');
    }

    public function test_protected_route_returns_json_401_without_accept_header(): void
    {
        Route::middleware(['api', 'auth:sanctum'])->get('/api/v1/_prive', fn () => 'ok');

        $this->get('/api/v1/_prive')->assertUnauthorized()->assertHeader('Content-Type', 'application/json');
    }

    public function test_technical_tables_exist_without_users_table(): void
    {
        foreach (['cache', 'jobs', 'personal_access_tokens'] as $table) {
            $this->assertTrue(Schema::hasTable($table), $table);
        }
        $this->assertFalse(Schema::hasTable('users'));
        $this->assertFalse(Schema::hasTable('sessions'));
    }
}
