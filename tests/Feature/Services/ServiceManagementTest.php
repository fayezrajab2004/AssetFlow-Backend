<?php

namespace Tests\Feature\Services;

use App\Models\CriticalService;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ServiceManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_active_users_can_list_only_their_organizations_services(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $ownService = $this->makeService($manager->organization_id, 'Emergency Power');
        $otherService = $this->makeService($this->makeOrganization()->id, 'Foreign Service');

        foreach (['maintenance_manager', 'technician', 'reporter'] as $role) {
            $actor = $role === 'maintenance_manager'
                ? $manager
                : $this->makeUser($role, $manager->organization_id);

            $this->actingAs($actor)->getJson('/api/services')
                ->assertOk()
                ->assertJsonCount(1, 'data')
                ->assertJsonPath('data.0.id', $ownService->id)
                ->assertJsonMissing(['id' => $otherService->id]);
        }
    }

    public function test_manager_can_create_a_service_in_own_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');

        foreach (['critical', 'important', 'normal'] as $criticality) {
            $response = $this->actingAs($manager)->postJson('/api/services', [
                'name' => 'Service '.$criticality,
                'criticality' => $criticality,
                'description' => 'Service description',
            ])->assertCreated()
                ->assertJsonPath('data.organization_id', $manager->organization_id)
                ->assertJsonPath('data.criticality', $criticality)
                ->assertJsonPath('data.description', 'Service description');

            $this->assertEquals(
                CriticalService::findOrFail($response->json('data.id'))->toArray(),
                $response->json('data'),
            );
        }

        $this->assertDatabaseCount('critical_services', 3);
    }

    public function test_active_users_can_show_service_from_own_organization(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $service = $this->makeService($manager->organization_id);

        foreach (['maintenance_manager', 'technician', 'reporter'] as $role) {
            $actor = $role === 'maintenance_manager'
                ? $manager
                : $this->makeUser($role, $manager->organization_id);

            $this->actingAs($actor)->getJson("/api/services/{$service->id}")
                ->assertOk()
                ->assertJsonPath('data.id', $service->id)
                ->assertJsonPath('data.name', $service->name);
        }
    }

    public function test_manager_can_update_service_fields_and_clear_description(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $service = $this->makeService($manager->organization_id);

        $this->actingAs($manager)->patchJson("/api/services/{$service->id}", [
            'name' => 'Updated Service',
            'criticality' => 'important',
            'description' => null,
        ])->assertOk()
            ->assertJsonPath('data.name', 'Updated Service')
            ->assertJsonPath('data.criticality', 'important')
            ->assertJsonPath('data.description', null);

        $service->refresh();
        $this->assertNull($service->description);
        $this->assertSame($manager->organization_id, $service->organization_id);

        $this->patchJson("/api/services/{$service->id}", [
            'criticality' => 'normal',
        ])->assertOk()->assertJsonPath('data.name', 'Updated Service');
    }

    public function test_cross_organization_services_are_not_found(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $foreign = $this->makeService($this->makeOrganization()->id);

        $this->actingAs($manager)->getJson("/api/services/{$foreign->id}")
            ->assertNotFound();
        $this->patchJson("/api/services/{$foreign->id}", [
            'name' => 'Changed',
        ])->assertNotFound();

        $this->assertSame('Test Service', $foreign->fresh()->name);
    }

    public function test_technicians_and_reporters_cannot_create_or_update_services(): void
    {
        $organization = $this->makeOrganization();
        $service = $this->makeService($organization->id);

        foreach (['technician', 'reporter'] as $role) {
            $actor = $this->makeUser($role, $organization->id);

            $this->actingAs($actor)->postJson('/api/services', [
                'name' => 'Denied Service',
                'criticality' => 'normal',
            ])->assertForbidden();

            $this->patchJson("/api/services/{$service->id}", [
                'name' => 'Changed',
            ])->assertForbidden();
        }

        $this->assertDatabaseCount('critical_services', 1);
        $this->assertSame('Test Service', $service->fresh()->name);
    }

    public function test_guest_and_inactive_users_cannot_access_service_endpoints(): void
    {
        $organization = $this->makeOrganization();
        $service = $this->makeService($organization->id);
        $requests = [
            ['get', '/api/services', []],
            ['post', '/api/services', ['name' => 'New', 'criticality' => 'normal']],
            ['get', "/api/services/{$service->id}", []],
            ['patch', "/api/services/{$service->id}", ['name' => 'Changed']],
        ];

        foreach ($requests as [$method, $path, $payload]) {
            $this->{$method.'Json'}($path, $payload)->assertUnauthorized();
        }

        $this->actingAs($this->makeUser('maintenance_manager', $organization->id, 'inactive'));

        foreach ($requests as [$method, $path, $payload]) {
            $this->{$method.'Json'}($path, $payload)->assertForbidden();
        }

        $this->assertSame('Test Service', $service->fresh()->name);
    }

    public function test_create_and_update_validate_name_criticality_and_description(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $service = $this->makeService($manager->organization_id);

        $this->actingAs($manager)->postJson('/api/services', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'criticality']);

        $this->postJson('/api/services', [
            'name' => str_repeat('a', 256),
            'criticality' => 'urgent',
            'description' => 42,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'criticality', 'description']);

        $this->patchJson("/api/services/{$service->id}", [
            'name' => '',
            'criticality' => 'urgent',
            'description' => 42,
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['name', 'criticality', 'description']);

        $this->patchJson("/api/services/{$service->id}", [
            'criticality' => null,
        ])->assertUnprocessable()->assertJsonValidationErrors('criticality');

        $this->assertSame('critical', $service->fresh()->criticality);
    }

    public function test_nonempty_client_organization_id_is_rejected_and_empty_value_cannot_reassign(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $otherOrganization = $this->makeOrganization();
        $service = $this->makeService($manager->organization_id);

        $this->actingAs($manager)->postJson('/api/services', [
            'name' => 'Rejected Service',
            'criticality' => 'normal',
            'organization_id' => $otherOrganization->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');

        $this->patchJson("/api/services/{$service->id}", [
            'organization_id' => $otherOrganization->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('organization_id');

        $this->patchJson("/api/services/{$service->id}", [
            'name' => 'Still Local',
            'organization_id' => '',
        ])->assertOk()->assertJsonPath('data.organization_id', $manager->organization_id);

        $this->assertSame($manager->organization_id, $service->fresh()->organization_id);
        $this->assertDatabaseMissing('critical_services', ['name' => 'Rejected Service']);
    }

    public function test_service_deletion_endpoint_does_not_exist(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $service = $this->makeService($manager->organization_id);

        $this->actingAs($manager)->deleteJson("/api/services/{$service->id}")
            ->assertStatus(405);
        $this->assertModelExists($service);
    }

    private function makeOrganization(): Organization
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        return $organization;
    }

    private function makeUser(
        string $role,
        ?int $organizationId = null,
        string $status = 'active',
    ): User {
        return User::factory()->create([
            'organization_id' => $organizationId ?? $this->makeOrganization()->id,
            'role' => $role,
            'status' => $status,
        ]);
    }

    private function makeService(int $organizationId, string $name = 'Test Service'): CriticalService
    {
        return CriticalService::create([
            'organization_id' => $organizationId,
            'name' => $name,
            'criticality' => 'critical',
            'description' => 'Original description',
        ]);
    }
}
