<?php

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Asset;
use App\Models\Issue;
use App\Models\Organization;
use App\Models\Site;
use App\Models\User;
use Illuminate\Support\Facades\DB;

$org = new Organization;
$org->name = 'Sprint 4 HTTP smoke';
$org->save();
$manager = User::factory()->create(['organization_id' => $org->id, 'role' => 'maintenance_manager', 'status' => 'active']);
$tech = User::factory()->create(['organization_id' => $org->id, 'role' => 'technician', 'status' => 'active']);
$reporter = User::factory()->create(['organization_id' => $org->id, 'role' => 'reporter', 'status' => 'active']);
$site = Site::create(['organization_id' => $org->id, 'name' => 'Smoke site']);
$asset = new Asset(['site_id' => $site->id, 'name' => 'Smoke asset', 'code' => 'SMOKE-ASSET', 'type' => 'Machine', 'status' => 'operational']);
$asset->organization_id = $org->id;
$asset->save();
$issue = Issue::factory()->forReporter($reporter, $asset)->create();
file_put_contents($argv[1], json_encode([
    'manager' => ['id' => $manager->id, 'email' => $manager->email],
    'tech' => ['id' => $tech->id, 'email' => $tech->email],
    'password' => 'password',
    'orgId' => $org->id,
    'issueId' => $issue->id,
    'assetId' => $asset->id,
    'issueStatus' => $issue->status->value,
    'assetStatus' => $asset->status->value,
]));
