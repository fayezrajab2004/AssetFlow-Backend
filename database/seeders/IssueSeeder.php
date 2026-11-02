<?php

namespace Database\Seeders;

use App\Models\Asset;
use App\Models\CriticalService;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use LogicException;

class IssueSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new LogicException('Demo data can only be seeded in local or testing environments.');
        }

        DB::transaction(function (): void {
            $organization = Organization::query()
                ->where('name', 'Demo Organization')
                ->firstOrFail();

            $reporter = User::query()->where('email', 'reporter@example.com')->first();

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
                || $reporter->role !== 'reporter'
                || $reporter->status !== 'active') {
                throw new LogicException('The demo reporter email is already used by another account.');
            }

            $site = Site::query()
                ->where('organization_id', $organization->id)
                ->where('name', 'Demo Site')
                ->first();

            if ($site === null) {
                $site = new Site;
                $site->organization_id = $organization->id;
                $site->name = 'Demo Site';
                $site->location = 'Main Building';
                $site->save();
            }

            $generator = $this->ensureAsset($organization, $site, 'DEMO-ASSET-001', 'Demo Generator', 'Generator');
            $pump = $this->ensureAsset($organization, $site, 'DEMO-ASSET-002', 'Demo Pump', 'Pump');

            $criticalService = $this->ensureService($organization, 'Emergency Power', 'critical');
            $normalService = $this->ensureService($organization, 'Facility Monitoring', 'normal');

            $generator->criticalServices()->syncWithoutDetaching([$criticalService->id, $normalService->id]);
            $pump->criticalServices()->syncWithoutDetaching([$normalService->id]);

            $this->ensureIssue($reporter, $generator, 'The generator makes an unusual noise during startup.', 'high');
            $this->ensureIssue($reporter, $pump, 'The pump is leaking water near its outlet valve.', 'medium');
        });
    }

    private function ensureAsset(Organization $organization, Site $site, string $code, string $name, string $type): Asset
    {
        $asset = Asset::query()->where('organization_id', $organization->id)->where('code', $code)->first();

        if ($asset === null) {
            $asset = new Asset;
            $asset->organization_id = $organization->id;
            $asset->site_id = $site->id;
            $asset->name = $name;
            $asset->code = $code;
            $asset->type = $type;
            $asset->status = 'operational';
            $asset->save();
        } elseif ((int) $asset->site_id !== (int) $site->id) {
            throw new LogicException("The demo asset code {$code} is already used by another asset.");
        }

        return $asset;
    }

    private function ensureService(Organization $organization, string $name, string $criticality): CriticalService
    {
        $service = CriticalService::query()->where('organization_id', $organization->id)->where('name', $name)->first();

        if ($service === null) {
            $service = CriticalService::query()->create([
                'organization_id' => $organization->id,
                'name' => $name,
                'criticality' => $criticality,
            ]);
        } elseif ($service->criticality !== $criticality) {
            throw new LogicException("The demo service {$name} has a different criticality.");
        }

        return $service;
    }

    private function ensureIssue(User $reporter, Asset $asset, string $description, string $manualSeverity): void
    {
        $exists = Issue::query()
            ->where('asset_id', $asset->id)
            ->where('reported_by', $reporter->id)
            ->exists();

        if (! $exists) {
            $issue = Issue::factory()->forReporter($reporter, $asset)->make(['description' => $description]);
            $issue->manual_severity = $manualSeverity;
            $issue->save();
        }
    }
}
