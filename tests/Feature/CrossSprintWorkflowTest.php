<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Foundation\Testing\RefreshDatabase;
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

        $workOrderId = $this->postJson('/api/work-orders', [
            'issue_id' => $issueId,
        ])->assertCreated()
            ->assertJsonPath('data.status', 'open')
            ->assertJsonPath('data.issue_id', $issueId)
            ->json('data.id');
        $this->patchJson("/api/work-orders/{$workOrderId}/assign", [
            'technician_id' => $technicianId,
        ])->assertOk()
            ->assertJsonPath('data.assigned_to', $technicianId);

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
        $started = $this->patchJson("/api/work-orders/{$workOrderId}/status", [
            'status' => 'in_progress',
        ])->assertOk()
            ->assertJsonPath('data.status', 'in_progress');
        $this->assertNotNull($started->json('data.started_at'));
        $this->patchJson("/api/work-orders/{$workOrderId}/notes", [
            'diagnosis' => 'Worn pump seal',
            'repair_notes' => 'Replaced the seal and tested pressure',
        ])->assertOk();
        $completed = $this->patchJson("/api/work-orders/{$workOrderId}/status", [
            'status' => 'completed',
        ])->assertOk()
            ->assertJsonPath('data.status', 'completed');
        $this->assertNotNull($completed->json('data.started_at'));
        $this->assertNotNull($completed->json('data.completed_at'));
        $workOrder = WorkOrder::findOrFail($workOrderId);
        $this->assertNotNull($workOrder->started_at);
        $this->assertNotNull($workOrder->completed_at);

        $this->assertDatabaseHas('work_orders', [
            'id' => $workOrderId,
            'organization_id' => $organization->id,
            'assigned_to' => $technicianId,
            'status' => 'completed',
            'diagnosis' => 'Worn pump seal',
            'repair_notes' => 'Replaced the seal and tested pressure',
        ]);
        $this->assertDatabaseHas('issues', ['id' => $issueId, 'status' => 'reported']);
        $this->assertDatabaseHas('assets', ['id' => $assetId, 'status' => 'operational']);

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web')
            ->getJson("/api/issues/{$issueId}")
            ->assertOk()
            ->assertJsonPath('data.priority.level', 'high');
        $this->getJson("/api/work-orders/{$workOrderId}")
            ->assertOk()
            ->assertJsonPath('data.status', 'completed')
            ->assertJsonPath('data.issue.description', 'The pump is leaking and cannot maintain water pressure.')
            ->assertJsonPath('data.asset.name', 'Water Pump');

        $this->getJson("/api/assets/{$assetId}/maintenance-history")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $workOrderId)
            ->assertJsonPath('data.0.issue_id', $issueId)
            ->assertJsonPath('data.0.diagnosis', 'Worn pump seal')
            ->assertJsonPath('data.0.repair_notes', 'Replaced the seal and tested pressure')
            ->assertJsonPath('data.0.technician_id', $technicianId)
            ->assertJsonPath('data.0.technician_name', $technician->name)
            ->assertJsonPath('data.0.completed_at', $completed->json('data.completed_at'));

        $this->getJson("/api/assets/{$assetId}/issues")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $issueId);

        $this->app['auth']->forgetGuards();
        $this->actingAs($reporter, 'web');
        $newIssueId = $this->postJson('/api/issues', [
            'asset_id' => $assetId,
            'description' => 'A second fault without a work order.',
        ])->assertCreated()->json('data.id');

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web')
            ->getJson("/api/assets/{$assetId}/issues")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newIssueId)
            ->assertJsonPath('data.1.id', $issueId);
        $this->assertDatabaseCount('work_orders', 1);
    }
}
