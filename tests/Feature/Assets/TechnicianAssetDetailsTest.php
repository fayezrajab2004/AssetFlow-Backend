<?php

namespace Tests\Feature\Assets;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TechnicianAssetDetailsTest extends TestCase
{
    use RefreshDatabase;

    public function test_assigned_technician_can_open_only_the_linked_asset_details(): void
    {
        $organization = new Organization;
        $organization->name = 'Hospital A';
        $organization->save();
        $manager = $this->user('maintenance_manager', $organization->id);
        $reporter = $this->user('reporter', $organization->id);
        $technician = $this->user('technician', $organization->id);
        $otherTechnician = $this->user('technician', $organization->id);
        $asset = $this->asset($organization->id);
        $unlinkedAsset = $this->asset($organization->id);
        $foreignOrganization = new Organization;
        $foreignOrganization->name = 'Hospital B';
        $foreignOrganization->save();
        $foreignAsset = $this->asset($foreignOrganization->id);

        $issue = Issue::factory()->forReporter($reporter, $asset)->create();
        WorkOrder::create([
            'organization_id' => $organization->id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician->id,
            'status' => 'open',
        ]);

        $this->actingAs($technician, 'web');
        $this->getJson("/api/assets/{$asset->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $asset->id)
            ->assertJsonMissingPath('data.serial_number');
        $this->getJson("/api/assets/{$unlinkedAsset->id}")->assertForbidden();
        $this->getJson("/api/assets/{$foreignAsset->id}")->assertNotFound();
        $this->getJson('/api/assets')->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($otherTechnician, 'web')
            ->getJson("/api/assets/{$asset->id}")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($reporter, 'web')
            ->getJson("/api/assets/{$asset->id}")->assertOk();
    }

    private function user(string $role, int $organizationId): User
    {
        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function asset(int $organizationId): Asset
    {
        $site = Site::create([
            'organization_id' => $organizationId,
            'name' => 'Site '.uniqid(),
        ]);
        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Asset '.uniqid(),
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
            'serial_number' => 'SN-'.uniqid(),
        ]);
        $asset->organization_id = $organizationId;
        $asset->save();

        return $asset;
    }
}
