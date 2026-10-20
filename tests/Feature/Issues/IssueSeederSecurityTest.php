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

    public function test_database_seeder_creates_a_demo_issue_in_testing(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertDatabaseHas('users', [
            'email' => 'reporter@example.com',
            'role' => 'reporter',
            'status' => 'active',
        ]);
        $this->assertDatabaseCount('issues', 1);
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
        $this->assertSame(1, Issue::query()->count());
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
