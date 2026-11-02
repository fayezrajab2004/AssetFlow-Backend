<?php

namespace Tests\Feature\Issues;

use App\Models\Issue;
use App\Models\Organization;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\IssueSeeder;
use Illuminate\Database\Seeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use LogicException;
use Tests\TestCase;

class IssueSeederSecurityTest extends TestCase
{
    use RefreshDatabase;

    public function test_database_seeder_rejects_production_before_creating_demo_accounts(): void
    {
        $this->assertSeederRejectsProduction(DatabaseSeeder::class);

        $this->assertDatabaseCount('organizations', 0);
        $this->assertDatabaseCount('users', 0);
    }

    public function test_issue_seeder_rejects_production_even_when_run_directly(): void
    {
        $this->assertSeederRejectsProduction(IssueSeeder::class);

        $this->assertDatabaseCount('users', 0);
    }

    public function test_database_seeder_creates_demo_accounts_assets_services_and_issues(): void
    {
        $this->seed(DatabaseSeeder::class);

        foreach (['test@example.com' => 'maintenance_manager', 'reporter@example.com' => 'reporter', 'technician@example.com' => 'technician'] as $email => $role) {
            $this->assertDatabaseHas('users', ['email' => $email, 'role' => $role, 'status' => 'active']);
            $this->assertTrue(Hash::check('password', User::query()->where('email', $email)->firstOrFail()->password));
        }

        $this->assertDatabaseCount('organizations', 1);
        $this->assertDatabaseCount('users', 3);
        $this->assertDatabaseCount('sites', 1);
        $this->assertDatabaseCount('assets', 2);
        $this->assertDatabaseCount('critical_services', 2);
        $this->assertDatabaseCount('asset_service', 3);
        $this->assertDatabaseCount('issues', 2);
        $this->assertDatabaseHas('issues', ['manual_severity' => 'high']);
        $this->assertDatabaseHas('issues', ['manual_severity' => 'medium']);

        $manager = User::query()->where('email', 'test@example.com')->firstOrFail();
        $issues = Issue::query()->with('asset')->get()->keyBy(fn (Issue $issue) => $issue->asset->code);

        $this->actingAs($manager)
            ->getJson('/api/issues/'.$issues['DEMO-ASSET-001']->id)
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'high')
            ->assertJsonPath('data.priority.level', 'high')
            ->assertJsonPath('data.priority.severity_source', 'manual');

        $this->actingAs($manager)
            ->getJson('/api/issues/'.$issues['DEMO-ASSET-002']->id)
            ->assertOk()
            ->assertJsonPath('data.impact.level', 'low')
            ->assertJsonPath('data.priority.level', 'low')
            ->assertJsonPath('data.priority.severity_used', 'medium');
    }

    public function test_issue_seeder_does_not_change_an_unrelated_account_with_the_demo_email(): void
    {
        $organization = new Organization;
        $organization->name = 'Demo Organization';
        $organization->save();
        $foreignOrganization = new Organization;
        $foreignOrganization->name = 'Another Organization';
        $foreignOrganization->save();
        $existingUser = User::factory()->create([
            'organization_id' => $foreignOrganization->id,
            'name' => 'Existing User',
            'email' => 'reporter@example.com',
            'password' => Hash::make('private-password'),
            'role' => 'maintenance_manager',
            'status' => 'inactive',
        ]);
        $originalPassword = $existingUser->password;

        try {
            (new IssueSeeder)->run();
            $this->fail('The seeder should reject an email collision.');
        } catch (LogicException $exception) {
            $this->assertSame(
                'The demo reporter email is already used by another account.',
                $exception->getMessage(),
            );
        }

        $existingUser->refresh();
        $this->assertSame($foreignOrganization->id, $existingUser->organization_id);
        $this->assertSame('maintenance_manager', $existingUser->role);
        $this->assertSame('inactive', $existingUser->status);
        $this->assertSame($originalPassword, $existingUser->password);
        $this->assertDatabaseCount('issues', 0);
    }

    public function test_database_seeder_rolls_back_when_a_demo_email_belongs_to_another_organization(): void
    {
        $foreignOrganization = new Organization;
        $foreignOrganization->name = 'Another Organization';
        $foreignOrganization->save();

        $existingUser = User::factory()->create([
            'organization_id' => $foreignOrganization->id,
            'email' => 'test@example.com',
            'password' => Hash::make('private-password'),
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);
        $originalPassword = $existingUser->password;

        try {
            $this->seed(DatabaseSeeder::class);
            $this->fail('The seeder should reject an email collision.');
        } catch (LogicException $exception) {
            $this->assertSame('The demo email test@example.com is already used by another account.', $exception->getMessage());
        }

        $this->assertDatabaseMissing('organizations', ['name' => 'Demo Organization']);
        $this->assertDatabaseCount('users', 1);
        $this->assertSame($originalPassword, $existingUser->fresh()->password);
    }

    public function test_rerunning_issue_seeder_preserves_the_demo_reporters_password(): void
    {
        $organization = new Organization;
        $organization->name = 'Demo Organization';
        $organization->save();
        (new IssueSeeder)->run();

        $reporter = User::query()->where('email', 'reporter@example.com')->firstOrFail();
        $reporter->password = Hash::make('changed-password');
        $reporter->save();
        $changedPassword = $reporter->password;

        (new IssueSeeder)->run();

        $this->assertSame($changedPassword, $reporter->fresh()->password);
        $this->assertSame(1, User::query()->where('email', 'reporter@example.com')->count());
        $this->assertSame(2, Issue::query()->count());
    }

    public function test_database_seeder_can_run_twice_without_changing_existing_demo_data(): void
    {
        $this->seed(DatabaseSeeder::class);

        $manager = User::query()->where('email', 'test@example.com')->firstOrFail();
        $manager->password = Hash::make('changed-password');
        $manager->save();
        $password = $manager->password;

        $issue = Issue::query()->where('manual_severity', 'high')->firstOrFail();
        $issue->manual_severity = 'low';
        $issue->description = 'The demo issue was edited by a local user.';
        $issue->save();

        $this->seed(DatabaseSeeder::class);

        foreach (['organizations' => 1, 'users' => 3, 'sites' => 1, 'assets' => 2, 'critical_services' => 2, 'asset_service' => 3, 'issues' => 2] as $table => $count) {
            $this->assertDatabaseCount($table, $count);
        }

        $this->assertSame($password, $manager->fresh()->password);
        $this->assertSame('low', $issue->fresh()->manual_severity);
        $this->assertSame('The demo issue was edited by a local user.', $issue->fresh()->description);
    }

    /**
     * @param  class-string<Seeder>  $seeder
     */
    private function assertSeederRejectsProduction(string $seeder): void
    {
        $previousEnvironment = app()->environment();
        app()->detectEnvironment(fn (): string => 'production');

        try {
            (new $seeder)->run();
            $this->fail('The seeder should reject production.');
        } catch (LogicException $exception) {
            $this->assertSame(
                'Demo data can only be seeded in local or testing environments.',
                $exception->getMessage(),
            );
        } finally {
            app()->detectEnvironment(fn (): string => $previousEnvironment);
        }
    }
}
