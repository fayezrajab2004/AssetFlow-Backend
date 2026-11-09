<?php

namespace Tests\Feature\WorkOrders;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TechnicianWorkOrdersTest extends TestCase
{
    use RefreshDatabase;

    public function test_technician_only_lists_and_views_their_assigned_orders(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $colleague = $this->makeUser('technician', $manager->organization_id);
        $mine = $this->makeWorkOrder($issue, $manager, $technician);
        $otherIssue = Issue::factory()->forReporter($issue->reporter, $issue->asset)->create();
        $other = $this->makeWorkOrder($otherIssue, $manager, $colleague);

        $this->actingAs($technician, 'web')
            ->getJson('/api/my-work-orders')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $mine);

        $this->getJson("/api/work-orders/{$mine}")
            ->assertOk()
            ->assertJsonPath('data.id', $mine)
            ->assertJsonPath('data.issue.description', $issue->description)
            ->assertJsonPath('data.asset.id', $issue->asset_id)
            ->assertJsonPath('data.asset.name', $issue->asset->name)
            ->assertJsonPath('data.status', 'open');

        $this->getJson("/api/work-orders/{$other}")->assertNotFound();
    }

    public function test_manager_can_view_organization_orders_but_cannot_use_technician_actions(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);

        $this->actingAs($manager, 'web');
        $this->getJson("/api/work-orders/{$order}")
            ->assertOk()
            ->assertJsonPath('data.id', $order)
            ->assertJsonPath('data.issue.description', $issue->description)
            ->assertJsonPath('data.asset.id', $issue->asset_id);
        $this->getJson('/api/my-work-orders')->assertForbidden();
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertForbidden();
        $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => 'Text'])
            ->assertForbidden();
    }

    public function test_manager_cannot_view_foreign_organization_order(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);
        $foreignManager = $this->makeUser('maintenance_manager');

        $this->actingAs($foreignManager, 'web')
            ->getJson("/api/work-orders/{$order}")
            ->assertNotFound();
    }

    public function test_details_do_not_expose_foreign_issue_from_inconsistent_order(): void
    {
        [$manager, $technician] = $this->makeContext();
        [, , $foreignIssue] = $this->makeContext();
        $order = DB::table('work_orders')->insertGetId([
            'organization_id' => $manager->organization_id,
            'issue_id' => $foreignIssue->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician->id,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($technician, 'web')
            ->getJson("/api/work-orders/{$order}")
            ->assertOk()
            ->assertJsonPath('data.issue', null)
            ->assertJsonPath('data.asset', null);
    }

    public function test_technician_list_is_paginated_and_bounded(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $this->makeWorkOrder($issue, $manager, $technician);

        $this->actingAs($technician, 'web')
            ->getJson('/api/my-work-orders?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }

    public function test_assigned_technician_can_start_open_work_once(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);
        $this->actingAs($technician, 'web');

        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertOk()
            ->assertJsonPath('data.status', 'in_progress');

        $this->assertDatabaseHas('work_orders', ['id' => $order, 'status' => 'in_progress']);
        $this->assertNotNull(DB::table('work_orders')->find($order)->started_at);
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertStatus(409);
    }

    public function test_assigned_technician_can_save_notes_only_while_work_is_in_progress(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);
        $this->actingAs($technician, 'web');

        $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => 'Broken seal'])
            ->assertStatus(409);

        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertOk();
        $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => 'Broken seal'])
            ->assertOk()
            ->assertJsonPath('data.diagnosis', 'Broken seal');
        $this->patchJson("/api/work-orders/{$order}/notes", ['repair_notes' => 'Seal replaced'])
            ->assertOk()
            ->assertJsonPath('data.repair_notes', 'Seal replaced');

        $this->assertDatabaseHas('work_orders', [
            'id' => $order,
            'diagnosis' => 'Broken seal',
            'repair_notes' => 'Seal replaced',
        ]);
    }

    public function test_work_can_be_completed_once_after_both_notes_are_present(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);
        $originalIssueStatus = $issue->status;
        $originalAssetStatus = $issue->asset->status;
        $this->actingAs($technician, 'web');

        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertOk();
        $this->patchJson("/api/work-orders/{$order}/notes", [
            'diagnosis' => 'Broken seal',
            'repair_notes' => 'Seal replaced',
        ])->assertOk();
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'completed'])
            ->assertOk()
            ->assertJsonPath('data.status', 'completed');

        $this->assertNotNull(DB::table('work_orders')->find($order)->completed_at);
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'completed'])
            ->assertStatus(409);
        $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => 'Changed'])
            ->assertStatus(409);
        $this->assertSame($originalIssueStatus, $issue->fresh()->status);
        $this->assertSame($originalAssetStatus, $issue->asset->fresh()->status);
    }

    public function test_open_work_cannot_be_completed_and_completed_work_cannot_be_restarted(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);
        $this->actingAs($technician, 'web');

        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'completed'])
            ->assertStatus(409);
        $this->assertDatabaseHas('work_orders', ['id' => $order, 'status' => 'open']);

        DB::table('work_orders')->where('id', $order)->update([
            'status' => 'completed',
            'started_at' => now(),
            'completed_at' => now(),
        ]);
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertStatus(409);
    }

    public function test_completion_requires_nonempty_diagnosis_and_repair_notes(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician, 'in_progress');
        $this->actingAs($technician, 'web');

        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'completed'])
            ->assertUnprocessable();
        $this->patchJson("/api/work-orders/{$order}/notes", [
            'diagnosis' => 'Broken seal',
            'repair_notes' => '   ',
        ])->assertOk();
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'completed'])
            ->assertUnprocessable();
        $this->assertDatabaseHas('work_orders', ['id' => $order, 'status' => 'in_progress']);
    }

    public function test_status_and_notes_validation_reject_invalid_input(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician, 'in_progress');
        $this->actingAs($technician, 'web');

        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'open'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
        $this->patchJson("/api/work-orders/{$order}/status", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('status');
        $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => ['invalid']])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('diagnosis');
        $this->patchJson("/api/work-orders/{$order}/notes", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('notes');

        $this->patchJson("/api/work-orders/{$order}/notes", [
            'diagnosis' => 'Checked the seal',
            'assigned_to' => 999,
            'organization_id' => 999,
            'status' => 'completed',
        ])->assertOk();
        $this->assertDatabaseHas('work_orders', [
            'id' => $order,
            'assigned_to' => $technician->id,
            'organization_id' => $manager->organization_id,
            'status' => 'in_progress',
        ]);
    }

    public function test_unauthenticated_and_reporter_users_cannot_access_workflow(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);

        $this->getJson('/api/my-work-orders')->assertUnauthorized();
        $this->getJson("/api/work-orders/{$order}")->assertUnauthorized();
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertUnauthorized();
        $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => 'Text'])
            ->assertUnauthorized();

        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $this->actingAs($reporter, 'web');
        $this->getJson('/api/my-work-orders')->assertForbidden();
        $this->getJson("/api/work-orders/{$order}")->assertForbidden();
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertForbidden();
        $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => 'Text'])
            ->assertForbidden();
    }

    public function test_inactive_technician_is_rejected(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);
        $technician->status = 'inactive';
        $technician->save();
        $this->actingAs($technician, 'web');

        $this->getJson('/api/my-work-orders')->assertForbidden();
        $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
            ->assertForbidden();
    }

    public function test_other_technician_and_other_organization_cannot_read_or_change_order(): void
    {
        [$manager, $technician, $issue] = $this->makeContext();
        $order = $this->makeWorkOrder($issue, $manager, $technician);
        $sameOrganization = $this->makeUser('technician', $manager->organization_id);
        $foreign = $this->makeUser('technician');

        foreach ([$sameOrganization, $foreign] as $user) {
            $this->actingAs($user, 'web');
            $this->getJson("/api/work-orders/{$order}")->assertNotFound();
            $this->patchJson("/api/work-orders/{$order}/status", ['status' => 'in_progress'])
                ->assertNotFound();
            $this->patchJson("/api/work-orders/{$order}/notes", ['diagnosis' => 'Text'])
                ->assertNotFound();
        }

        $this->assertDatabaseHas('work_orders', ['id' => $order, 'status' => 'open']);
    }

    /** @return array{User, User, Issue} */
    private function makeContext(): array
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        $manager = $this->makeUser('maintenance_manager', $organization->id);
        $technician = $this->makeUser('technician', $organization->id);
        $reporter = $this->makeUser('reporter', $organization->id);
        $site = Site::create([
            'organization_id' => $organization->id,
            'name' => 'Site '.uniqid(),
        ]);
        $asset = new Asset([
            'site_id' => $site->id,
            'name' => 'Asset '.uniqid(),
            'code' => 'ASSET-'.uniqid(),
            'type' => 'Machine',
            'status' => 'operational',
        ]);
        $asset->organization_id = $organization->id;
        $asset->save();
        $issue = Issue::factory()->forReporter($reporter, $asset)->create();

        return [$manager, $technician, $issue];
    }

    private function makeUser(string $role, ?int $organizationId = null): User
    {
        if ($organizationId === null) {
            $organization = new Organization;
            $organization->name = 'Organization '.uniqid();
            $organization->save();
            $organizationId = $organization->id;
        }

        return User::factory()->create([
            'organization_id' => $organizationId,
            'role' => $role,
            'status' => 'active',
        ]);
    }

    private function makeWorkOrder(
        Issue $issue,
        User $manager,
        ?User $technician,
        string $status = 'open',
    ): int {
        return DB::table('work_orders')->insertGetId([
            'organization_id' => $issue->organization_id,
            'issue_id' => $issue->id,
            'created_by' => $manager->id,
            'assigned_to' => $technician?->id,
            'status' => $status,
            'started_at' => $status === 'open' ? null : now(),
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
