<?php

namespace Tests\Feature\Issues;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class IssueManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_reporter_can_create_issue_for_asset_in_own_organization(): void
    {
        $reporter = $this->makeUser('reporter');
        $asset = $this->makeAsset($reporter->organization_id);

        $this->actingAs($reporter, 'web')
            ->postJson('/api/issues', [
                'asset_id' => $asset->id,
                'description' => 'The generator makes an unusual noise during startup.',
            ])
            ->assertCreated()
            ->assertJsonPath('data.organization_id', $reporter->organization_id)
            ->assertJsonPath('data.asset_id', $asset->id)
            ->assertJsonPath('data.reported_by', $reporter->id)
            ->assertJsonPath('data.status', 'reported')
            ->assertJsonPath('data.asset.code', $asset->code)
            ->assertJsonPath('data.reporter.name', $reporter->name)
            ->assertJsonMissingPath('data.reporter.email');

        $this->assertDatabaseHas('issues', [
            'organization_id' => $reporter->organization_id,
            'asset_id' => $asset->id,
            'reported_by' => $reporter->id,
            'status' => 'reported',
        ]);
    }

    public function test_create_validates_description_and_organization_asset_scope(): void
    {
        $reporter = $this->makeUser('reporter');
        $foreignAsset = $this->makeAsset($this->makeOrganization()->id);

        $this->actingAs($reporter, 'web')
            ->postJson('/api/issues', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['asset_id', 'description']);

        $this->postJson('/api/issues', [
            'asset_id' => $foreignAsset->id,
            'description' => 'A valid description for a foreign organization asset.',
        ])->assertUnprocessable()->assertJsonValidationErrors('asset_id');

        $this->postJson('/api/issues', [
            'asset_id' => $this->makeAsset($reporter->organization_id)->id,
            'description' => 'Too short',
        ])->assertUnprocessable()->assertJsonValidationErrors('description');

        $this->assertDatabaseCount('issues', 0);
    }

    public function test_client_cannot_override_server_controlled_issue_fields(): void
    {
        $reporter = $this->makeUser('reporter');
        $asset = $this->makeAsset($reporter->organization_id);
        $otherUser = $this->makeUser('reporter', $reporter->organization_id);

        $this->actingAs($reporter, 'web')
            ->postJson('/api/issues', [
                'asset_id' => $asset->id,
                'description' => 'A valid description that must not be stored.',
                'organization_id' => $this->makeOrganization()->id,
                'reported_by' => $otherUser->id,
                'status' => 'under_review',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors([
                'organization_id',
                'reported_by',
                'status',
            ]);

        $this->assertDatabaseCount('issues', 0);
    }

    public function test_only_reporter_can_create_issues(): void
    {
        $organization = $this->makeOrganization();
        $asset = $this->makeAsset($organization->id);

        foreach (['maintenance_manager', 'technician'] as $role) {
            $actor = $this->makeUser($role, $organization->id);

            $this->actingAs($actor, 'web')
                ->postJson('/api/issues', [
                    'asset_id' => $asset->id,
                    'description' => 'This issue must be rejected for the current role.',
                ])
                ->assertForbidden();
        }

        $this->assertDatabaseCount('issues', 0);
    }

    public function test_manager_lists_only_organization_issues_newest_first(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $asset = $this->makeAsset($manager->organization_id);
        $older = $this->makeIssue($reporter, $asset, 'Older issue description.');
        $newer = $this->makeIssue($reporter, $asset, 'Newer issue description.');

        $foreignReporter = $this->makeUser('reporter');
        $this->makeIssue(
            $foreignReporter,
            $this->makeAsset($foreignReporter->organization_id),
            'Foreign issue description.',
        );

        $this->actingAs($manager, 'web')
            ->getJson('/api/issues')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newer->id)
            ->assertJsonPath('data.1.id', $older->id)
            ->assertJsonPath('data.0.asset.id', $asset->id)
            ->assertJsonPath('data.0.reporter.id', $reporter->id)
            ->assertJsonMissing(['description' => 'Foreign issue description.']);
    }

    public function test_issue_listing_uses_bounded_cursor_pagination_without_n_plus_one_queries(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $asset = $this->makeAsset($manager->organization_id);

        foreach (range(1, 6) as $number) {
            $this->makeIssue($reporter, $asset, "Issue description number {$number}.");
        }

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($manager, 'web')
            ->getJson('/api/issues?per_page=2')
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('meta.per_page', 2);

        $this->assertNotNull($response->json('links.next'));

        $selectQueries = collect(DB::getQueryLog())
            ->filter(fn (array $query) => str_starts_with(
                strtolower(ltrim($query['query'])),
                'select',
            ));

        $this->assertLessThanOrEqual(3, $selectQueries->count());

        $this->getJson('/api/issues?per_page=101')
            ->assertUnprocessable()
            ->assertJsonValidationErrors('per_page');
    }

    public function test_manager_can_view_own_organization_issue_but_not_foreign_issue(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $issue = $this->makeIssue(
            $reporter,
            $this->makeAsset($manager->organization_id),
            'Visible issue description.',
        );

        $foreignReporter = $this->makeUser('reporter');
        $foreignIssue = $this->makeIssue(
            $foreignReporter,
            $this->makeAsset($foreignReporter->organization_id),
            'Foreign issue description.',
        );

        $this->actingAs($manager, 'web')
            ->getJson("/api/issues/{$issue->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $issue->id);

        $this->getJson("/api/issues/{$foreignIssue->id}")->assertNotFound();
    }

    public function test_reporter_can_view_only_own_issue_details(): void
    {
        $reporter = $this->makeUser('reporter');
        $asset = $this->makeAsset($reporter->organization_id);
        $ownIssue = $this->makeIssue($reporter, $asset, 'Own issue description.');
        $otherIssue = $this->makeIssue(
            $this->makeUser('reporter', $reporter->organization_id),
            $asset,
            'Another reporter issue.',
        );

        $this->actingAs($reporter, 'web')
            ->getJson("/api/issues/{$ownIssue->id}")
            ->assertOk()
            ->assertJsonPath('data.id', $ownIssue->id);

        $this->getJson("/api/issues/{$otherIssue->id}")->assertNotFound();
    }

    public function test_reporter_my_issues_contains_only_authenticated_reporters_issues(): void
    {
        $reporter = $this->makeUser('reporter');
        $asset = $this->makeAsset($reporter->organization_id);
        $ownIssue = $this->makeIssue($reporter, $asset, 'Own report description.');
        $otherIssue = $this->makeIssue(
            $this->makeUser('reporter', $reporter->organization_id),
            $asset,
            'Other report description.',
        );

        $this->actingAs($reporter, 'web')
            ->getJson('/api/my-issues')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $ownIssue->id)
            ->assertJsonMissing(['id' => $otherIssue->id]);
    }

    public function test_role_boundaries_apply_to_list_show_and_my_issues(): void
    {
        $organization = $this->makeOrganization();
        $reporter = $this->makeUser('reporter', $organization->id);
        $manager = $this->makeUser('maintenance_manager', $organization->id);
        $technician = $this->makeUser('technician', $organization->id);
        $issue = $this->makeIssue(
            $reporter,
            $this->makeAsset($organization->id),
            'Role boundary issue.',
        );

        $this->actingAs($reporter, 'web')
            ->getJson('/api/issues')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($manager, 'web')
            ->getJson('/api/my-issues')
            ->assertForbidden();

        $this->app['auth']->forgetGuards();
        $this->actingAs($technician, 'web')
            ->getJson('/api/issues')
            ->assertForbidden();
        $this->getJson('/api/my-issues')->assertForbidden();
        $this->getJson("/api/issues/{$issue->id}")->assertForbidden();
    }

    public function test_guest_and_inactive_users_cannot_access_issue_endpoints(): void
    {
        $reporter = $this->makeUser('reporter');
        $issue = $this->makeIssue(
            $reporter,
            $this->makeAsset($reporter->organization_id),
            'Authentication boundary issue.',
        );
        $requests = [
            ['get', '/api/issues', []],
            ['get', '/api/my-issues', []],
            ['get', "/api/issues/{$issue->id}", []],
            ['post', '/api/issues', [
                'asset_id' => $issue->asset_id,
                'description' => 'Authentication boundary description.',
            ]],
        ];

        foreach ($requests as [$method, $path, $payload]) {
            $this->{$method.'Json'}($path, $payload)->assertUnauthorized();
        }

        $inactive = $this->makeUser(
            'reporter',
            $reporter->organization_id,
            'inactive',
        );
        $this->actingAs($inactive, 'web');

        foreach ($requests as [$method, $path, $payload]) {
            $this->{$method.'Json'}($path, $payload)->assertForbidden();
        }
    }

    public function test_issue_mutation_endpoints_outside_sprint_scope_do_not_exist(): void
    {
        $manager = $this->makeUser('maintenance_manager');
        $reporter = $this->makeUser('reporter', $manager->organization_id);
        $issue = $this->makeIssue(
            $reporter,
            $this->makeAsset($manager->organization_id),
            'Immutable sprint issue.',
        );

        $this->actingAs($manager, 'web')
            ->patchJson("/api/issues/{$issue->id}", ['status' => 'under_review'])
            ->assertStatus(405);
        $this->deleteJson("/api/issues/{$issue->id}")->assertStatus(405);

        $this->assertSame('reported', $issue->fresh()->status->value);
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

    private function makeAsset(int $organizationId): Asset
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
        ]);
        $asset->organization_id = $organizationId;
        $asset->save();

        return $asset;
    }

    private function makeIssue(
        User $reporter,
        Asset $asset,
        string $description,
    ): Issue {
        return Issue::factory()
            ->forReporter($reporter, $asset)
            ->create(['description' => $description]);
    }
}
