<?php

namespace Tests\Feature\Users;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_manager_lists_only_users_in_own_organization_without_passwords(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $colleague = $this->makeUser('technician', $manager->organization_id);
        $outsider = $this->makeUser('reporter');

        $this->actingAs($manager)->getJson('/api/users')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $colleague->id)
            ->assertJsonFragment(['id' => $colleague->id])
            ->assertJsonMissing(['id' => $outsider->id])
            ->assertDontSee('password');
    }

    public function test_manager_creates_user_in_own_organization_with_hashed_password(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        $response = $this->actingAs($manager)->postJson('/api/users', [
            'name' => 'New Technician',
            'email' => 'new@example.com',
            'role' => 'technician',
            'password' => 'secret123',
        ])->assertCreated()
            ->assertJsonPath('data.organization_id', $manager->organization_id)
            ->assertJsonPath('data.status', 'active')
            ->assertDontSee('password');

        $created = User::findOrFail($response->json('data.id'));
        $this->assertSame('New Technician', $response->json('data.name'));
        $this->assertSame('new@example.com', $response->json('data.email'));
        $this->assertSame('technician', $response->json('data.role'));
        $this->assertArrayNotHasKey('password', $response->json('data'));
        $this->assertArrayNotHasKey('remember_token', $response->json('data'));
        $this->assertTrue(Hash::check('secret123', $created->password));
        $this->assertNotSame('secret123', $created->password);
    }

    public function test_manager_can_show_user_in_own_organization_without_password(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('reporter', $manager->organization_id);

        $this->actingAs($manager)->getJson("/api/users/{$target->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $target->id)
            ->assertDontSee('password');
    }

    public function test_manager_can_update_another_users_details_role_and_password(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('technician', $manager->organization_id);

        $this->actingAs($manager)->patchJson("/api/users/{$target->id}", [
            'name' => 'Updated User',
            'email' => 'updated@example.com',
            'role' => 'reporter',
            'password' => 'newsecret123',
        ])->assertOk()
            ->assertJsonPath('data.role', 'reporter')
            ->assertJsonPath('data.name', 'Updated User')
            ->assertDontSee('password');

        $target->refresh();
        $this->assertSame('updated@example.com', $target->email);
        $this->assertTrue(Hash::check('newsecret123', $target->password));
    }

    public function test_manager_can_update_another_user_without_changing_password(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('technician', $manager->organization_id);
        $oldHash = $target->password;

        $this->actingAs($manager)->patchJson("/api/users/{$target->id}", [
            'name' => 'Changed Name',
        ])->assertOk();

        $this->assertSame($oldHash, $target->fresh()->password);
    }

    public function test_manager_can_deactivate_and_reactivate_another_user(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('technician', $manager->organization_id);

        $this->actingAs($manager)->patchJson("/api/users/{$target->id}/status", [
            'status' => 'inactive',
        ])->assertOk()->assertJsonPath('data.status', 'inactive');

        $this->assertSame('inactive', $target->fresh()->status);

        $this->patchJson("/api/users/{$target->id}/status", [
            'status' => 'active',
        ])->assertOk()->assertJsonPath('data.status', 'active');

        $this->assertSame('active', $target->fresh()->status);
    }

    public function test_cross_organization_targets_are_not_found_for_show_update_and_status(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $outsider = $this->makeUser('technician');

        $this->actingAs($manager)->getJson("/api/users/{$outsider->id}")->assertNotFound();
        $this->patchJson("/api/users/{$outsider->id}", [
            'name' => 'Changed',
        ])->assertNotFound();
        $this->patchJson("/api/users/{$outsider->id}/status", [
            'status' => 'inactive',
        ])->assertNotFound();

        $this->assertSame('technician', $outsider->fresh()->role);
        $this->assertSame('active', $outsider->fresh()->status);
    }

    public function test_technician_and_reporter_cannot_manage_users(): void
    {
        foreach (['technician', 'reporter'] as $role) {
            $actor = $this->makeUser($role);
            $target = $this->makeUser('reporter', $actor->organization_id);

            $this->actingAs($actor)->getJson('/api/users')->assertForbidden();
            $this->postJson('/api/users', $this->validPayload())->assertForbidden();
            $this->getJson("/api/users/{$target->id}")->assertForbidden();
            $this->patchJson("/api/users/{$target->id}", ['name' => 'Changed'])->assertForbidden();
            $this->patchJson("/api/users/{$target->id}/status", ['status' => 'inactive'])->assertForbidden();
        }
    }

    public function test_create_and_update_validate_required_fields_roles_and_passwords(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('technician', $manager->organization_id);

        $this->actingAs($manager)->postJson('/api/users', [
            'name' => '', 'email' => 'invalid', 'role' => 'admin', 'password' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'role', 'password']);

        $this->postJson('/api/users', [
            'name' => 'Missing Password', 'email' => 'missing@example.com', 'role' => 'reporter',
        ])->assertUnprocessable()->assertJsonValidationErrors(['password']);

        $this->patchJson("/api/users/{$target->id}", [
            'name' => '', 'email' => 'invalid', 'role' => 'admin', 'password' => '',
        ])->assertUnprocessable()->assertJsonValidationErrors(['name', 'email', 'role', 'password']);

        $this->patchJson("/api/users/{$target->id}/status", [
            'status' => 'suspended',
        ])->assertUnprocessable()->assertJsonValidationErrors(['status']);

        $this->patchJson("/api/users/{$target->id}/status", [])
            ->assertUnprocessable()->assertJsonValidationErrors(['status']);
    }

    public function test_email_must_be_globally_unique_on_create_and_update(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('technician', $manager->organization_id);
        $outsider = $this->makeUser('reporter');

        $this->actingAs($manager)->postJson('/api/users', array_merge(
            $this->validPayload(), ['email' => $outsider->email],
        ))->assertUnprocessable()->assertJsonValidationErrors(['email']);

        $this->patchJson("/api/users/{$target->id}", [
            'email' => $outsider->email,
        ])->assertUnprocessable()->assertJsonValidationErrors(['email']);

        $this->patchJson("/api/users/{$target->id}", [
            'email' => $target->email,
        ])->assertOk();
    }

    public function test_guest_and_inactive_manager_cannot_access_any_user_endpoint(): void
    {
        $target = $this->makeUser('technician');
        $paths = [
            ['get', '/api/users', null],
            ['post', '/api/users', $this->validPayload()],
            ['get', "/api/users/{$target->id}", null],
            ['patch', "/api/users/{$target->id}", ['name' => 'Changed']],
            ['patch', "/api/users/{$target->id}/status", ['status' => 'inactive']],
        ];

        foreach ($paths as [$method, $path, $payload]) {
            $this->{$method.'Json'}($path, $payload ?? [])->assertUnauthorized();
        }

        $inactive = $this->makeUser('maintenance_manager', $target->organization_id, 'inactive');
        $this->actingAs($inactive);

        foreach ($paths as [$method, $path, $payload]) {
            $this->{$method.'Json'}($path, $payload ?? [])->assertForbidden();
        }
    }

    public function test_manager_can_update_own_profile_and_password_but_cannot_change_own_role(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        $this->actingAs($manager)->patchJson("/api/users/{$manager->id}", [
            'name' => 'My New Name',
            'email' => 'mynew@example.com',
            'password' => 'newsecret123',
        ])->assertOk()->assertDontSee('password');

        $manager->refresh();
        $this->assertSame('My New Name', $manager->name);
        $this->assertSame('mynew@example.com', $manager->email);
        $this->assertTrue(Hash::check('newsecret123', $manager->password));

        $this->patchJson("/api/users/{$manager->id}", [
            'role' => 'reporter',
        ])->assertForbidden();

        $this->assertSame('maintenance_manager', $manager->fresh()->role);
    }

    public function test_manager_cannot_deactivate_own_account(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        $this->actingAs($manager)->patchJson("/api/users/{$manager->id}/status", [
            'status' => 'inactive',
        ])->assertForbidden();

        $this->assertSame('active', $manager->fresh()->status);
    }

    public function test_organization_changes_and_status_change_on_general_update_are_rejected(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('technician', $manager->organization_id);
        $other = $this->makeUser('reporter');

        $this->actingAs($manager)->postJson('/api/users', array_merge(
            $this->validPayload(), ['organization_id' => $other->organization_id],
        ))->assertUnprocessable()->assertJsonValidationErrors('organization_id');

        $this->patchJson("/api/users/{$target->id}", [
            'organization_id' => $other->organization_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');

        $this->patchJson("/api/users/{$target->id}/status", [
            'status' => 'inactive', 'organization_id' => $other->organization_id,
        ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');

        $this->patchJson("/api/users/{$target->id}", [
            'status' => 'inactive',
        ])->assertUnprocessable()->assertJsonValidationErrors('status');

        $this->assertSame($manager->organization_id, $target->fresh()->organization_id);
        $this->assertSame('active', $target->fresh()->status);
    }

    public function test_user_deletion_endpoint_does_not_exist(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $target = $this->makeUser('technician', $manager->organization_id);

        $this->actingAs($manager)->deleteJson("/api/users/{$target->id}")
            ->assertStatus(405);
        $this->assertModelExists($target);
    }

    private function makeUser(
        string $role,
        ?int $organizationId = null,
        string $status = 'active',
    ): User {
        if ($organizationId === null) {
            $organization = new Organization;
            $organization->name = 'Organization '.uniqid();
            $organization->save();
            $organizationId = $organization->id;
        }

        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function validPayload(): array
    {
        return [
            'name' => 'New User',
            'email' => 'new-user@example.com',
            'role' => 'technician',
            'password' => 'secret123',
        ];
    }
}
