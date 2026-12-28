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

        $this->workOrder($asset, $manager, $reporter, ['assigned_to' => $technician->id]);

        $this->getJson("/api/assets/{$asset->id}")->assertUnauthorized();
        $technician->forceFill(['status' => 'inactive'])->save();
        $this->actingAs($technician, 'web')
            ->getJson("/api/assets/{$asset->id}")->assertForbidden();
        $technician->forceFill(['status' => 'active'])->save();
        $this->app['auth']->forgetGuards();
        $this->actingAs($technician, 'web');
        $this->getJson("/api/assets/{$asset->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $asset->id)
            ->assertJsonPath('data.status', 'operational')
            ->assertJsonPath('data.maintenance_history', [])
            ->assertJsonMissingPath('data.serial_number');
        $this->getJson("/api/assets/{$unlinkedAsset->id}")->assertForbidden();
        $this->getJson("/api/assets/{$foreignAsset->id}")->assertNotFound();
        $this->getJson('/api/assets')->assertForbidden();
        $this->getJson("/api/assets/{$asset->id}/maintenance-history")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($otherTechnician, 'web')
            ->getJson("/api/assets/{$asset->id}")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($reporter, 'web');
        $this->getJson("/api/assets/{$asset->id}")->assertOk()
            ->assertJsonMissingPath('data.maintenance_history')
            ->assertJsonMissingPath('data.serial_number');
        $this->getJson("/api/assets/{$asset->id}/maintenance-history")->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web');
        $this->getJson("/api/assets/{$asset->id}")->assertOk()
            ->assertJsonPath('data.serial_number', $asset->serial_number)
            ->assertJsonMissingPath('data.maintenance_history');
        $this->getJson("/api/assets/{$asset->id}/maintenance-history")->assertOk();
    }

    public function test_technician_retains_access_until_the_last_assigned_order_is_completed(): void
    {
        [$asset, $manager, $reporter, $technician] = $this->context();
        $assignment = ['assigned_to' => $technician->id];
        $first = $this->workOrder($asset, $manager, $reporter, $assignment);
        $second = $this->workOrder($asset, $manager, $reporter, $assignment + ['status' => 'in_progress']);
        $this->workOrder($asset, $manager, $reporter);

        $this->actingAs($technician, 'web');
        $path = "/api/assets/{$asset->id}";
        $this->getJson($path)->assertOk();
        $first->update(['status' => 'completed', 'completed_at' => now()]);
        $this->getJson($path)->assertOk()->assertJsonCount(1, 'data.maintenance_history');
        $second->update(['status' => 'completed', 'completed_at' => now()]);
        $this->getJson($path)->assertForbidden();
    }

    public function test_technician_sees_only_the_latest_five_completed_records_and_safe_fields(): void
    {
        [$asset, $manager, $reporter, $technician] = $this->context();
        $this->workOrder($asset, $manager, $reporter, [
            'assigned_to' => $technician->id,
            'status' => 'in_progress',
            'completed_at' => '2026-12-31 00:00:00',
        ]);

        foreach ([24, 20, 26, 22, 25, 23, 26] as $index => $day) {
            $this->workOrder($asset, $manager, $reporter, [
                'status' => 'completed',
                'completed_at' => "2026-12-{$day} 00:00:00",
                'repair_notes' => "Repair {$index}",
                'diagnosis' => 'Internal diagnosis',
                'maintenance_type' => 'external',
                'external_provider_name' => 'Private provider',
                'external_provider_contact' => 'Private contact',
                'external_reason' => 'Private reason',
                'external_service_cost' => '123.45',
            ], "Issue {$index}");
        }

        $this->workOrder($this->asset($asset->organization_id), $manager, $reporter, [
            'status' => 'completed',
            'completed_at' => '2026-12-30 00:00:00',
        ]);

        $response = $this->actingAs($technician, 'web')->getJson("/api/assets/{$asset->id}")
            ->assertOk()
            ->assertJsonMissingPath('data.serial_number')
            ->assertJsonCount(5, 'data.maintenance_history');

        $this->assertSame([
            ['completed_at' => '2026-12-26T00:00:00.000000Z', 'maintenance_type' => 'external', 'issue_summary' => 'Issue 6', 'repair_notes' => 'Repair 6'],
            ['completed_at' => '2026-12-26T00:00:00.000000Z', 'maintenance_type' => 'external', 'issue_summary' => 'Issue 2', 'repair_notes' => 'Repair 2'],
            ['completed_at' => '2026-12-25T00:00:00.000000Z', 'maintenance_type' => 'external', 'issue_summary' => 'Issue 4', 'repair_notes' => 'Repair 4'],
            ['completed_at' => '2026-12-24T00:00:00.000000Z', 'maintenance_type' => 'external', 'issue_summary' => 'Issue 0', 'repair_notes' => 'Repair 0'],
            ['completed_at' => '2026-12-23T00:00:00.000000Z', 'maintenance_type' => 'external', 'issue_summary' => 'Issue 5', 'repair_notes' => 'Repair 5'],
        ], $response->json('data.maintenance_history'));
    }

    public function test_completed_records_without_a_date_or_repair_notes_preserve_missing_data(): void
    {
        [$asset, $manager, $reporter, $technician] = $this->context();
        $this->workOrder($asset, $manager, $reporter, ['assigned_to' => $technician->id]);
        $this->workOrder($asset, $manager, $reporter, ['status' => 'completed'], 'Undated repair');
        $this->workOrder($asset, $manager, $reporter, [
            'status' => 'completed',
            'completed_at' => '2026-12-20 00:00:00',
        ]);

        $this->actingAs($technician, 'web')->getJson("/api/assets/{$asset->id}")
            ->assertOk()
            ->assertJsonCount(2, 'data.maintenance_history')
            ->assertJsonPath('data.maintenance_history.0.completed_at', '2026-12-20T00:00:00.000000Z')
            ->assertJsonPath('data.maintenance_history.1.completed_at', null)
            ->assertJsonPath('data.maintenance_history.1.issue_summary', 'Undated repair')
            ->assertJsonPath('data.maintenance_history.1.repair_notes', null);
    }

    private function context(): array
    {
        $organization = new Organization;
        $organization->name = 'Hospital A';
        $organization->save();

        return [
            $this->asset($organization->id),
            $this->user('maintenance_manager', $organization->id),
            $this->user('reporter', $organization->id),
            $this->user('technician', $organization->id),
        ];
    }

    private function workOrder(Asset $asset, User $manager, User $reporter, array $attributes = [], string $description = 'Reported fault'): WorkOrder
    {
        $issue = Issue::factory()->forReporter($reporter, $asset)->create(['description' => $description]);

        return WorkOrder::create($attributes + [
            'organization_id' => $asset->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'status' => 'open',
        ]);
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
