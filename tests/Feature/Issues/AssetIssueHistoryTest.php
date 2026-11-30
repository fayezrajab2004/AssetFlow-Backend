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

class AssetIssueHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_history_includes_all_asset_issues_in_stable_cursor_order(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $oldest = $this->makeIssue($reporter, $asset, 'Oldest issue', '2026-11-20 10:00:00');
        $middle = $this->makeIssue($reporter, $asset, 'Middle issue', '2026-11-20 10:00:00');
        $newest = $this->makeIssue($reporter, $asset, 'Newest issue', '2026-11-21 10:00:00');
        $otherAsset = $this->makeAsset($manager->organization_id);
        $this->makeIssue($reporter, $otherAsset, 'Different asset', '2026-11-22 10:00:00');

        DB::table('work_orders')->insert([
            'organization_id' => $manager->organization_id,
            'issue_id' => $middle->id,
            'created_by' => $manager->id,
            'status' => 'open',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'web');
        $firstPage = $this->getJson("/api/assets/{$asset->id}/issues?per_page=2")
            ->assertOk()
            ->assertJsonCount(2, 'data')
            ->assertJsonPath('data.0.id', $newest->id)
            ->assertJsonPath('data.0.description', 'Newest issue')
            ->assertJsonPath('data.0.status', 'reported')
            ->assertJsonPath('data.1.id', $middle->id);

        $this->assertNotNull($firstPage->json('links.next'));
        $this->getJson($firstPage->json('links.next'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $oldest->id)
            ->assertJsonPath('data.0.created_at', $oldest->created_at->toISOString());
    }

    public function test_empty_asset_returns_an_empty_history(): void
    {
        [$manager, , $asset] = $this->makeContext();

        $this->actingAs($manager, 'web')
            ->getJson("/api/assets/{$asset->id}/issues")
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_manager_cannot_read_foreign_asset_or_foreign_issue(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        [, $foreignReporter, $foreignAsset] = $this->makeContext();
        $own = $this->makeIssue($reporter, $asset, 'Own issue');
        $this->makeIssue($foreignReporter, $foreignAsset, 'Foreign asset issue');

        DB::table('issues')->insert([
            'organization_id' => $foreignReporter->organization_id,
            'asset_id' => $asset->id,
            'reported_by' => $foreignReporter->id,
            'description' => 'Inconsistent foreign issue',
            'status' => 'reported',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->actingAs($manager, 'web');
        $this->getJson("/api/assets/{$foreignAsset->id}/issues?organization_id={$foreignReporter->organization_id}")
            ->assertNotFound();
        $this->getJson("/api/assets/{$asset->id}/issues")
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.id', $own->id);
    }

    public function test_asset_with_a_foreign_site_returns_not_found(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        [, , $foreignAsset] = $this->makeContext();
        $asset->site_id = $foreignAsset->site_id;
        $asset->save();
        $this->makeIssue($reporter, $asset, 'Issue on an inconsistent asset');

        $this->actingAs($manager, 'web');
        $this->getJson("/api/assets/{$asset->id}")
            ->assertNotFound();
        $this->getJson("/api/assets/{$asset->id}/issues")
            ->assertNotFound();
    }

    public function test_history_requires_authentication_active_manager_and_valid_query(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $path = "/api/assets/{$asset->id}/issues";
        $this->getJson($path)->assertUnauthorized();

        $this->app['auth']->forgetGuards();
        $this->actingAs($reporter, 'web')->getJson($path)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $technician = User::factory()->create([
            'organization_id' => $manager->organization_id,
            'role' => 'technician',
            'status' => 'active',
        ]);
        $this->actingAs($technician, 'web')->getJson($path)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $manager->status = 'inactive';
        $manager->save();
        $this->actingAs($manager, 'web')->getJson($path)->assertForbidden();

        $this->app['auth']->forgetGuards();
        $manager->status = 'active';
        $manager->save();
        $this->actingAs($manager, 'web');
        $this->getJson("{$path}?per_page=0")->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson("{$path}?per_page=101")->assertUnprocessable()->assertJsonValidationErrors('per_page');
        $this->getJson("{$path}?cursor[]=invalid")->assertUnprocessable()->assertJsonValidationErrors('cursor');
    }

    public function test_cursor_pages_keep_null_created_at_issues_without_gaps(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $tieLow = $this->makeIssue($reporter, $asset, 'Older tie', '2026-11-20 10:00:00');
        $tieHigh = $this->makeIssue($reporter, $asset, 'Newer tie', '2026-11-20 10:00:00');
        $newest = $this->makeIssue($reporter, $asset, 'Newest', '2026-11-21 10:00:00');
        $nullLow = $this->makeIssue($reporter, $asset, 'Null low');
        $nullMiddle = $this->makeIssue($reporter, $asset, 'Null middle');
        $nullHigh = $this->makeIssue($reporter, $asset, 'Null high');
        DB::table('issues')->whereIn('id', [$nullLow->id, $nullMiddle->id, $nullHigh->id])
            ->update(['created_at' => null]);

        $expected = [
            $newest->id, $tieHigh->id, $tieLow->id,
            $nullHigh->id, $nullMiddle->id, $nullLow->id,
        ];
        $this->actingAs($manager, 'web');
        $url = "/api/assets/{$asset->id}/issues?per_page=2";
        $actual = [];
        $secondPage = null;

        for ($page = 1; $page <= 3; $page++) {
            $response = $this->getJson($url)
                ->assertOk()
                ->assertJsonCount(2, 'data');
            $actual = array_merge($actual, array_column($response->json('data'), 'id'));
            if ($page === 2) {
                $secondPage = $response;
                $response->assertJsonPath('data.1.created_at', null);
            }
            $url = $response->json('links.next');
            if ($page < 3) {
                $this->assertNotNull($url);
            }
        }

        $this->assertNull($url);
        $this->assertSame($expected, $actual);
        $this->assertCount(6, array_unique($actual));
        $this->getJson($secondPage->json('links.prev'))
            ->assertOk()
            ->assertJsonPath('data.0.id', $newest->id)
            ->assertJsonPath('data.1.id', $tieHigh->id);
    }

    public function test_get_history_does_not_change_issue_or_work_order_records(): void
    {
        [$manager, $reporter, $asset] = $this->makeContext();
        $issue = $this->makeIssue($reporter, $asset, 'Read only issue');
        $updatedAt = $issue->updated_at;

        $this->actingAs($manager, 'web')
            ->getJson("/api/assets/{$asset->id}/issues")
            ->assertOk();

        $this->assertSame($updatedAt->toISOString(), $issue->fresh()->updated_at->toISOString());
        $this->assertDatabaseCount('issues', 1);
        $this->assertDatabaseCount('work_orders', 0);
    }

    /** @return array{User, User, Asset} */
    private function makeContext(): array
    {
        $organization = new Organization;
        $organization->name = 'Organization '.uniqid();
        $organization->save();

        $manager = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
        $reporter = User::factory()->create([
            'organization_id' => $organization->id,
            'role' => 'reporter',
            'status' => 'active',
        ]);

        return [$manager, $reporter, $this->makeAsset($organization->id)];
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
        ?string $createdAt = null,
    ): Issue {
        return Issue::factory()->forReporter($reporter, $asset)->create([
            'description' => $description,
            ...($createdAt === null ? [] : ['created_at' => $createdAt]),
        ]);
    }
}
