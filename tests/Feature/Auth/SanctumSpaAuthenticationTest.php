<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SanctumSpaAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_user_can_log_in(): void
    {
        $user = $this->createUser('active');

        $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertOk()->assertJsonPath('user.id', $user->id);

        $this->assertAuthenticatedAs($user, 'web');
    }

    public function test_inactive_user_cannot_log_in(): void
    {
        $user = $this->createUser('inactive');

        $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertGuest('web');
    }

    public function test_invalid_credentials_are_rejected(): void
    {
        $user = $this->createUser('active');

        $this->postJson('/login', [
            'email' => $user->email,
            'password' => 'wrong-password',
        ])->assertUnprocessable()->assertJsonValidationErrors('email');

        $this->assertGuest('web');
    }

    public function test_authenticated_user_can_access_me(): void
    {
        $user = $this->createUser('active');

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/me')
            ->assertOk()
            ->assertJsonPath('id', $user->id)
            ->assertJsonPath('status', 'active');
    }

    public function test_guest_cannot_access_me(): void
    {
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_inactive_user_cannot_access_me(): void
    {
        $user = $this->createUser('inactive');

        $this->actingAs($user, 'web')
            ->getJson('/api/v1/me')
            ->assertForbidden();
    }

    public function test_logout_invalidates_authentication(): void
    {
        $user = $this->createUser('active');

        $this->actingAs($user, 'web')
            ->postJson('/logout')
            ->assertOk();

        $this->assertGuest('web');
        $this->getJson('/api/v1/me')->assertUnauthorized();
    }

    public function test_cors_allows_credentialed_spa_requests_on_auth_routes(): void
    {
        foreach (['/sanctum/csrf-cookie', '/login', '/logout', '/api/v1/me'] as $path) {
            $response = $this->withHeaders([
                'Origin' => 'http://localhost:5173',
                'Access-Control-Request-Method' => 'POST',
            ])->options($path);

            $response->assertNoContent();
            $response->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173');
            $response->assertHeader('Access-Control-Allow-Credentials', 'true');
        }
    }

    private function createUser(string $status): User
    {
        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'Test Organization',
        ]);

        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => 'maintenance_manager',
            'status' => $status,
        ]);
    }
}
