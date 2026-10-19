<?php

namespace Database\Seeders;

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

        $organizationId = DB::table('organizations')->insertGetId([
            'name' => 'Demo Organization',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        User::factory()->create([
            'organization_id' => $organizationId,
            'name' => 'Test User',
            'email' => 'test@example.com',
            'role' => 'maintenance_manager',
            'status' => 'active',
        ]);

        $this->call(IssueSeeder::class);
    }
}
