<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CrossSprintWorkflowTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_priority_flows_into_a_technicians_completed_work_order(): void
    {
        Http::preventStrayRequests();

        $organization = new Organization;
        $organization->name = 'Cross Sprint Organization';
        $organization->save();

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
        $this->actingAs($manager, 'web');

        $technicianId = $this->postJson('/api/users', [
            'name' => 'Repair Technician',
            'email' => 'repair-tech@example.test',
            'role' => 'technician',
            'password' => 'local-test-password',
        ])->assertCreated()->json('data.id');
        $reporterId = $this->postJson('/api/users', [
            'name' => 'Issue Reporter',
            'email' => 'issue-reporter@example.test',
            'role' => 'reporter',
            'password' => 'local-test-password',
        ])->assertCreated()->json('data.id');

        $siteId = $this->postJson('/api/sites', [
            'name' => 'Pump Station',
        ])->assertCreated()->json('data.id');
        $assetId = $this->postJson('/api/assets', [
            'name' => 'Water Pump',
            'code' => 'PUMP-001',
            'type' => 'Pump',
            'site_id' => $siteId,
            'status' => 'operational',
        ])->assertCreated()->json('data.id');
        $serviceId = $this->postJson('/api/services', [
            'name' => 'Water Supply',
            'criticality' => 'critical',
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/assets/{$assetId}/services", [
            'service_id' => $serviceId,
        ])->assertCreated();

        $reporter = User::findOrFail($reporterId);
        $this->app['auth']->forgetGuards();
        $this->actingAs($reporter, 'web');
        $issueId = $this->postJson('/api/issues', [
            'asset_id' => $assetId,
            'description' => 'The pump is leaking and cannot maintain water pressure.',
        ])->assertCreated()
            ->assertJsonPath('data.organization_id', $organization->id)
            ->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web');
        $this->getJson("/api/issues/{$issueId}")
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'high')
            ->assertJsonPath('data.priority.level', null);

        $analysis = [
            'category' => 'mechanical',
            'severity' => 'low',
            'possible_causes' => ['Worn seal'],
            'suggested_checks' => ['Inspect the seal after shutdown'],
        ];
        Http::fake([
            'generativelanguage.googleapis.com/*' => Http::response([
                'candidates' => [
                    ['content' => ['parts' => [['text' => json_encode($analysis, JSON_THROW_ON_ERROR)]]]],
                ],
            ]),
        ]);

        $this->postJson("/api/issues/{$issueId}/analyze")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');
        Http::assertSentCount(1);

        $this->getJson("/api/issues/{$issueId}")
            ->assertOk()
            ->assertJsonPath('data.priority.level', 'medium')
            ->assertJsonPath('data.priority.severity_source', 'ai');

        $this->patchJson("/api/issues/{$issueId}/severity", [
            'manual_severity' => 'high',
        ])->assertOk();
        $this->getJson("/api/issues/{$issueId}")
            ->assertOk()
            ->assertJsonPath('data.priority.level', 'high')
            ->assertJsonPath('data.priority.severity_source', 'manual');

        // Replace this setup with the manager's create/assign API after its Foundation PR lands.
        $workOrderId = DB::table('work_orders')->insertGetId([
            'organization_id' => $organization->id,
            'issue_id' => $issueId,
            'created_by' => $manager->id,
            'assigned_to' => $technicianId,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $technician = User::findOrFail($technicianId);
        $this->app['auth']->forgetGuards();
        $this->actingAs($technician, 'web');
        $this->getJson('/api/my-work-orders')
            ->assertOk()
            ->assertJsonPath('data.0.id', $workOrderId);
        $this->getJson("/api/work-orders/{$workOrderId}")
            ->assertOk()
            ->assertJsonPath('data.id', $workOrderId);

        $this->patchJson("/api/work-orders/{$workOrderId}/status", [
            'status' => 'completed',
        ])->assertStatus(409);
        $this->patchJson("/api/work-orders/{$workOrderId}/status", [
            'status' => 'in_progress',
        ])->assertOk();
        $this->patchJson("/api/work-orders/{$workOrderId}/notes", [
            'diagnosis' => 'Worn pump seal',
            'repair_notes' => 'Replaced the seal and tested pressure',
        ])->assertOk();
        $this->patchJson("/api/work-orders/{$workOrderId}/status", [
            'status' => 'completed',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertDatabaseHas('work_orders', [
            'id' => $workOrderId,
            'organization_id' => $organization->id,
            'assigned_to' => $technicianId,
            'status' => 'completed',
        ]);
        $this->assertDatabaseHas('issues', ['id' => $issueId, 'status' => 'reported']);
        $this->assertDatabaseHas('assets', ['id' => $assetId, 'status' => 'operational']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web')
            ->getJson("/api/issues/{$issueId}")
            ->assertOk()
            ->assertJsonPath('data.priority.level', 'high');
    }
}
