<?php

namespace Tests\Feature\WorkOrders;

use App\Http\Resources\WorkOrders\WorkOrderResource;
use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use App\Models\WorkOrder;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class WorkOrderFoundationTest extends TestCase
{
    use RefreshDatabase;

    public function test_work_orders_table_has_required_columns(): void
    {
        $this->assertTrue(Schema::hasTable('work_orders'));
        $this->assertTrue(Schema::hasColumns('work_orders', [
            'id',
            'organization_id',
            'issue_id',
            'created_by',
            'assigned_to',
            'status',
            'diagnosis',
            'repair_notes',
            'started_at',
            'completed_at',
            'created_at',
            'updated_at',
        ]));
    }

    public function test_work_order_and_inverse_relationships_return_the_correct_records(): void
    {
        [$organization, $issue, $manager, $technician] = $this->makeContext();
        $workOrder = WorkOrder::create([
            'organization_id' => $organization->id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician->id,
        ]);

        $this->assertTrue($workOrder->issue->is($issue));
        $this->assertTrue($workOrder->organization->is($organization));
        $this->assertTrue($workOrder->creator->is($manager));
        $this->assertTrue($workOrder->technician->is($technician));
        $this->assertTrue($issue->workOrder->is($workOrder));
        $this->assertTrue($manager->createdWorkOrders->first()->is($workOrder));
        $this->assertTrue($technician->assignedWorkOrders->first()->is($workOrder));
        $this->assertTrue($organization->workOrders->first()->is($workOrder));
    }

    public function test_assignee_can_be_null_and_status_defaults_to_open(): void
    {
        [$organization, $issue, $manager] = $this->makeContext();
        $workOrder = WorkOrder::create([
            'organization_id' => $organization->id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
        ])->fresh();

        $this->assertNull($workOrder->assigned_to);
        $this->assertNull($workOrder->technician);
        $this->assertSame('open', $workOrder->status);
    }

    public function test_database_rejects_a_second_work_order_for_the_same_issue(): void
    {
        [$organization, $issue, $manager] = $this->makeContext();
        $attributes = [
            'organization_id' => $organization->id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
        ];
        WorkOrder::create($attributes);

        $this->expectException(QueryException::class);
        WorkOrder::create($attributes);
    }

    public function test_started_and_completed_dates_are_cast_to_datetime(): void
    {
        [$organization, $issue, $manager] = $this->makeContext();
        $workOrder = WorkOrder::create([
            'organization_id' => $organization->id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'started_at' => '2026-11-07 09:00:00',
            'completed_at' => '2026-11-07 10:00:00',
        ])->fresh();

        $this->assertInstanceOf(Carbon::class, $workOrder->started_at);
        $this->assertInstanceOf(Carbon::class, $workOrder->completed_at);
    }

    public function test_resource_returns_agreed_fields_and_serializes_nullable_dates(): void
    {
        [$organization, $issue, $manager, $technician] = $this->makeContext();
        $workOrder = WorkOrder::create([
            'organization_id' => $organization->id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician->id,
            'diagnosis' => 'Worn bearing',
            'repair_notes' => 'Replace bearing',
        ])->fresh();

        $resource = (new WorkOrderResource($workOrder))->resolve(new Request);
        $this->assertSame([
            'id' => $workOrder->id,
            'issue_id' => $issue->id,
            'organization_id' => $organization->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician->id,
            'status' => 'open',
            'maintenance_type' => 'internal',
            'external_provider_name' => null,
            'external_provider_contact' => null,
            'external_reason' => null,
            'external_service_cost' => null,
            'diagnosis' => 'Worn bearing',
            'repair_notes' => 'Replace bearing',
            'started_at' => null,
            'completed_at' => null,
            'created_at' => $workOrder->created_at->toISOString(),
            'updated_at' => $workOrder->updated_at->toISOString(),
        ], $resource);

        $workOrder->started_at = '2026-11-07 09:00:00';
        $workOrder->completed_at = '2026-11-07 10:00:00';
        $workOrder->save();
        $workOrder->refresh();

        $datedResource = (new WorkOrderResource($workOrder))->resolve(new Request);
        $this->assertSame($workOrder->started_at->toISOString(), $datedResource['started_at']);
        $this->assertSame($workOrder->completed_at->toISOString(), $datedResource['completed_at']);
    }

    private function makeContext(): array
    {
        $organization = new Organization;
        $organization->name = 'Test Organization';
        $organization->save();

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
        $technician = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'technician',
            'status' => 'active',
        ]);
        $reporter = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'reporter',
            'status' => 'active',
        ]);
        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Test Site',
        ]);
        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Test Asset',
            'code' => 'ASSET-WO-1',
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $organization->id;
        $asset->save();

        $issue = Issue::factory()->forReporter($reporter, $asset)->create();

        return [$organization, $issue, $manager, $technician];
    }
}
