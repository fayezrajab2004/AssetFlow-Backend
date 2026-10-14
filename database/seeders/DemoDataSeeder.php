<?php

namespace Database\Seeders;

use App\Enums\AssetStatus;
use App\Models\Asset;
use App\Models\CriticalService;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;

class DemoDataSeeder extends Seeder
{
    public function run(): void
    {
        if (app()->environment('production')) {
            throw new LogicException('DemoDataSeeder cannot run in production.');
        }

        $email = (string) config('demo.manager_email');
        $configuredPassword = config('demo.manager_password');
        $passwordWasGenerated = ! is_string($configuredPassword) || $configuredPassword === '';
        $password = $passwordWasGenerated ? Str::random(20) : $configuredPassword;

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new InvalidArgumentException('DEMO_MANAGER_EMAIL must be a valid email address.');
        }

        if (strlen($password) < 12) {
            throw new InvalidArgumentException('DEMO_MANAGER_PASSWORD must contain at least 12 characters.');
        }

        DB::transaction(function () use ($email, $password): void {
            $organization = $this->organization();
            $this->manager($organization, $email, $password);

            $mainSite = $this->site($organization, 'Main Operations Site', [
                'description' => 'Primary site for the AssetFlow demonstration.',
                'location' => 'Ramallah',
            ]);
            $backupSite = $this->site($organization, 'Backup Operations Site', [
                'description' => 'Secondary site used for continuity scenarios.',
                'location' => 'Nablus',
            ]);

            $generator = $this->asset($organization, $mainSite, 'GEN-001', [
                'name' => 'Emergency Generator',
                'type' => 'generator',
                'status' => AssetStatus::Operational,
                'description' => 'Supplies emergency power to the primary site.',
                'manufacturer' => 'Caterpillar',
                'model' => 'DE110E2',
                'serial_number' => 'DEMO-GEN-001',
            ]);
            $networkSwitch = $this->asset($organization, $mainSite, 'NET-001', [
                'name' => 'Core Network Switch',
                'type' => 'network_switch',
                'status' => AssetStatus::Operational,
                'description' => 'Connects the primary site network segments.',
                'manufacturer' => 'Cisco',
                'model' => 'C9300-24T',
                'serial_number' => 'DEMO-NET-001',
            ]);
            $backupUps = $this->asset($organization, $backupSite, 'UPS-001', [
                'name' => 'Backup UPS',
                'type' => 'ups',
                'status' => AssetStatus::UnderMaintenance,
                'description' => 'Provides short-term backup power during transfer.',
                'manufacturer' => 'APC',
                'model' => 'Galaxy VS',
                'serial_number' => 'DEMO-UPS-001',
            ]);

            $emergencyPower = $this->criticalService($organization, 'Emergency Power', [
                'criticality' => 'critical',
                'description' => 'Keeps essential systems powered during an outage.',
            ]);
            $networkConnectivity = $this->criticalService($organization, 'Network Connectivity', [
                'criticality' => 'important',
                'description' => 'Maintains connectivity between operational systems.',
            ]);
            $facilityMonitoring = $this->criticalService($organization, 'Facility Monitoring', [
                'criticality' => 'normal',
                'description' => 'Supports monitoring and operational visibility.',
            ]);

            $generator->criticalServices()->sync([
                $emergencyPower->getKey(),
                $facilityMonitoring->getKey(),
            ]);
            $networkSwitch->criticalServices()->sync([
                $networkConnectivity->getKey(),
                $facilityMonitoring->getKey(),
            ]);
            $backupUps->criticalServices()->sync([
                $emergencyPower->getKey(),
                $networkConnectivity->getKey(),
            ]);
        });

        $this->command?->info("Demo manager email: {$email}");

        if ($passwordWasGenerated) {
            $this->command?->warn("Generated demo password: {$password}");
        } else {
            $this->command?->line('Demo password loaded from DEMO_MANAGER_PASSWORD.');
        }
    }

    private function organization(): Organization
    {
        $organization = Organization::query()
            ->where('name', 'AssetFlow Demo Organization')
            ->firstOrNew();

        $organization->forceFill([
            'name' => 'AssetFlow Demo Organization',
        ])->save();

        return $organization;
    }

    private function manager(Organization $organization, string $email, string $password): User
    {
        $manager = User::query()
            ->where('email', $email)
            ->firstOrNew();

        $manager->forceFill([
            'organization_id' => $organization->getKey(),
            'name' => 'Demo Maintenance Manager',
            'email' => $email,
            'email_verified_at' => now(),
            'password' => $password,
            'role' => 'maintenance_manager',
            'status' => 'active',
        ])->save();

        return $manager;
    }

    /**
     * @param  array{description: string, location: string}  $attributes
     */
    private function site(Organization $organization, string $name, array $attributes): Site
    {
        $site = Site::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', $name)
            ->firstOrNew();

        $site->forceFill([
            'organization_id' => $organization->getKey(),
            'name' => $name,
            ...$attributes,
        ])->save();

        return $site;
    }

    /**
     * @param  array{name: string, type: string, status: AssetStatus, description: string, manufacturer: string, model: string, serial_number: string}  $attributes
     */
    private function asset(
        Organization $organization,
        Site $site,
        string $code,
        array $attributes,
    ): Asset {
        $asset = Asset::query()
            ->where('organization_id', $organization->getKey())
            ->where('code', $code)
            ->firstOrNew();

        $asset->forceFill([
            'organization_id' => $organization->getKey(),
            'site_id' => $site->getKey(),
            'code' => $code,
            ...$attributes,
        ])->save();

        return $asset;
    }

    /**
     * @param  array{criticality: string, description: string}  $attributes
     */
    private function criticalService(
        Organization $organization,
        string $name,
        array $attributes,
    ): CriticalService {
        $service = CriticalService::query()
            ->where('organization_id', $organization->getKey())
            ->where('name', $name)
            ->firstOrNew();

        $service->forceFill([
            'organization_id' => $organization->getKey(),
            'name' => $name,
            ...$attributes,
        ])->save();

        return $service;
    }
}
