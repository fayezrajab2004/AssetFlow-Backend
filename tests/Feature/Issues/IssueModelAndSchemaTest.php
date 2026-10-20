<?php

namespace Tests\Feature\Issues;

use App\Enums\IssueStatus;
use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use InvalidArgumentException;
use Tests\TestCase;

class IssueModelAndSchemaTest extends TestCase
{
    use RefreshDatabase;

    public function test_issue_table_contains_only_sprint_two_core_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('issues', [
            'id',
            'organization_id',
            'asset_id',
            'reported_by',
            'description',
            'status',
            'created_at',
            'updated_at',
        ]));

        foreach (['priority', 'impact', 'resolved_at', 'work_order_id'] as $column) {
            $this->assertFalse(Schema::hasColumn('issues', $column));
        }
    }

    public function test_issue_status_and_required_relationships_are_connected(): void
    {
        [$organization, $reporter, $asset] = $this->makeContext();
        $issue = Issue::factory()
            ->forReporter($reporter, $asset)
            ->create();

        $this->assertSame(IssueStatus::Reported, $issue->status);
        $this->assertTrue($issue->organization->is($organization));
        $this->assertTrue($issue->asset->is($asset));
        $this->assertTrue($issue->reporter->is($reporter));
        $this->assertTrue($organization->issues->first()->is($issue));
        $this->assertTrue($asset->issues->first()->is($issue));
        $this->assertTrue($reporter->reportedIssues->first()->is($issue));
    }

    public function test_tenant_and_reporter_fields_are_not_mass_assignable(): void
    {
        $issue = new Issue([
            'organization_id' => 99,
            'reported_by' => 88,
            'asset_id' => 77,
            'description' => 'Protected attributes stay server controlled.',
            'status' => 'under_review',
        ]);

        $this->assertNull($issue->organization_id);
        $this->assertNull($issue->reported_by);
        $this->assertNull($issue->status);
        $this->assertSame(77, $issue->asset_id);
    }

    public function test_issue_factory_rejects_cross_organization_context(): void
    {
        [, $reporter] = $this->makeContext();
        [, , $foreignAsset] = $this->makeContext();

        $this->expectException(InvalidArgumentException::class);

        Issue::factory()->forReporter($reporter, $foreignAsset);
    }

    public function test_asset_with_issue_cannot_be_deleted(): void
    {
        [, $reporter, $asset] = $this->makeContext();
        Issue::factory()->forReporter($reporter, $asset)->create();

        $this->expectException(QueryException::class);

        $asset->delete();
    }

    /**
     * @return array{Organization, User, Asset}
     */
    private function makeContext(): array
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        $reporter = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'reporter',
            'status' => 'active',
        ]);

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

        return [$organization, $reporter, $asset];
    }
}
