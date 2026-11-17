<?php

require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use Illuminate\Support\Facades\DB;

$f = json_decode(file_get_contents($argv[1]), true);
$wo = DB::table('work_orders')->find($f['orderId']);
$issue = DB::table('issues')->find($f['issueId']);
$asset = DB::table('assets')->find($f['assetId']);
$ok = $wo && $wo->status === 'completed' && $wo->started_at && $wo->completed_at
    && strtotime($wo->completed_at) >= strtotime($wo->started_at)
    && $wo->assigned_to === $f['tech']['id']
    && $wo->diagnosis === 'Broken seal' && $wo->repair_notes === 'Seal replaced'
    && $issue->status === $f['issueStatus'] && $asset->status === $f['assetStatus'];
echo $ok ? "DB verification PASS\n" : "DB verification FAIL\n";
exit($ok ? 0 : 1);
