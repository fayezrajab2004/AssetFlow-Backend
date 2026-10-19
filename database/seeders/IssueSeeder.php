<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Hash;
use LogicException;

class IssueSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Demo data can only be seeded in local or testing environments.');
        }

        $organization = Organization::query()
            ->where('name', 'Demo Organization')
            ->firstOrFail();

        $reporter = User::query()
            ->where('email', 'reporter@example.com')
            ->first();

        if ($reporter === null) {
            $reporter = new User;
            $reporter->organization_id = $organization->id;
            $reporter->name = 'Demo Reporter';
            $reporter->email = 'reporter@example.com';
            $reporter->password = Hash::make('password');
            $reporter->role = 'reporter';
            $reporter->status = 'active';
            $reporter->save();
        } elseif ((int) $reporter->organization_id !== (int) $organization->id
            || $reporter->name !== 'Demo Reporter'
            || $reporter->role !== 'reporter'
            || $reporter->status !== 'active') {
            throw new LogicException('The demo reporter email is already used by another account.');
        }

        $site = Site::query()
            ->where('organization_id', $organization->id)
            ->where('name', 'Demo Site')
            ->first() ?? new Site;
        $site->organization_id = $organization->id;
        $site->name = 'Demo Site';
        $site->location = 'Main Building';
        $site->save();

        $asset = Asset::query()
            ->where('organization_id', $organization->id)
            ->where('code', 'DEMO-ASSET-001')
            ->first() ?? new Asset;
        $asset->organization_id = $organization->id;
        $asset->site_id = $site->id;
        $asset->name = 'Demo Generator';
        $asset->code = 'DEMO-ASSET-001';
        $asset->type = 'Generator';
        $asset->status = 'operational';
        $asset->save();

        if (! Issue::query()
            ->where('asset_id', $asset->id)
            ->where('reported_by', $reporter->id)
            ->exists()) {
            Issue::factory()
                ->forReporter($reporter, $asset)
                ->create([
                    'description' => 'The generator makes an unusual noise during startup.',
                ]);
        }
    }
}
