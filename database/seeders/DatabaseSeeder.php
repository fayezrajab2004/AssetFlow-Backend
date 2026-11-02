<?php

namespace Database\Seeders;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Demo data can only be seeded in local or testing environments.');
        }

        DB::transaction(function (): void {
            $organization = Organization::query()->where('name', 'Demo Organization')->first();

            if ($organization === null) {
                $organization = new Organization;
                $organization->name = 'Demo Organization';
                $organization->save();
            }

            $this->ensureDemoUser($organization, 'Test User', 'test@example.com', 'maintenance_manager');
            $this->ensureDemoUser($organization, 'Demo Technician', 'technician@example.com', 'technician');

            $this->call(IssueSeeder::class);
        });
    }

    private function ensureDemoUser(Organization $organization, string $name, string $email, string $role): void
    {
        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            User::factory()->create([
                'organization_id' => $organization->id,
                'name' => $name,
                'email' => $email,
                'role' => $role,
                'status' => 'active',
            ]);

            return;
        }

        if ((int) $user->organization_id !== (int) $organization->id
            || $user->role !== $role
            || $user->status !== 'active') {
            throw new LogicException("The demo email {$email} is already used by another account.");
        }
    }
}
