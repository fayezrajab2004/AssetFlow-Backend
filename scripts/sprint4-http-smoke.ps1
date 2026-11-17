# Runs only against a newly created, temporary SQLite database.
$ErrorActionPreference = 'Stop'
$root = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$tmpRoot = [IO.Path]::GetFullPath([IO.Path]::GetTempPath())
$runDir = Join-Path $tmpRoot ('assetflow-sprint4-smoke-' + [guid]::NewGuid().ToString('N'))
$server = $null

try {
    New-Item -ItemType Directory -Path $runDir | Out-Null
    $cachePath = Join-Path $runDir 'config.php'
    if ([IO.Path]::GetPathRoot($cachePath) -ne [IO.Path]::GetPathRoot($root)) {
        throw 'The temporary directory must be on the application drive.'
    }
    $env:APP_CONFIG_CACHE = $cachePath.Substring($cachePath.IndexOf('\')) # Laravel treats a leading backslash as absolute.
    $env:APP_ENV = 'local' # Laravel must enforce CSRF outside its unit-test mode.
    $env:APP_DEBUG = 'false'
    $env:DB_CONNECTION = 'sqlite'
    $env:DB_DATABASE = Join-Path $runDir 'smoke.sqlite'
    $env:DB_URL = ''
    $env:SESSION_DRIVER = 'database'
    $env:CACHE_STORE = 'array'
    $env:QUEUE_CONNECTION = 'sync'
    $env:SANCTUM_STATEFUL_DOMAINS = 'localhost:5173'
    New-Item -ItemType File -Path $env:DB_DATABASE | Out-Null

    $listener = [Net.Sockets.TcpListener]::new([Net.IPAddress]::Loopback, 0)
    $listener.Start()
    $port = $listener.LocalEndpoint.Port
    $listener.Stop()
    $env:APP_URL = "http://localhost:$port"

    Push-Location $root
    try {
        $isolationCheck = Join-Path $runDir 'assert-isolated.php'
        @'
<?php
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$database = realpath(getenv('DB_DATABASE'));
$cache = $app->getCachedConfigPath();
exit(config('database.default') === 'sqlite'
    && $database !== false
    && realpath(config('database.connections.sqlite.database')) === $database
    && ! config('database.connections.sqlite.url')
    && ! file_exists($cache)
    && realpath(dirname($cache)) === realpath(dirname($database)) ? 0 : 1);
'@ | Set-Content -LiteralPath $isolationCheck -Encoding ascii
        & php $isolationCheck
        if ($LASTEXITCODE -ne 0) { throw 'Isolated SQLite configuration could not be verified.' }
        & php artisan migrate --force --quiet
        if ($LASTEXITCODE -ne 0) { throw 'Isolated migration failed.' }
        $fixture = Join-Path $runDir 'fixture.json'
        & php (Join-Path $PSScriptRoot 'sprint4-smoke-seed.php') $fixture
        if ($LASTEXITCODE -ne 0) { throw 'Fixture creation failed.' }

        $php = (Get-Command php -ErrorAction Stop).Source
        $server = Start-Process -FilePath $php -ArgumentList "-S localhost:$port -t public public/index.php" -WorkingDirectory $root -WindowStyle Hidden -RedirectStandardOutput (Join-Path $runDir 'server.out') -RedirectStandardError (Join-Path $runDir 'server.err') -PassThru
        $ready = $false
        for ($i = 0; $i -lt 40; $i++) {
            try {
                $health = Invoke-WebRequest -Uri "http://localhost:$port/up" -UseBasicParsing -TimeoutSec 2
                if ($health.StatusCode -eq 200) { $ready = $true; break }
            } catch { }
            Start-Sleep -Milliseconds 250
        }
        if (-not $ready) { throw 'Local HTTP server did not become ready.' }

        & node (Join-Path $PSScriptRoot 'sprint4-smoke-client.cjs') $fixture "http://localhost:$port"
        if ($LASTEXITCODE -ne 0) { throw 'HTTP smoke scenarios failed.' }
        & php (Join-Path $PSScriptRoot 'sprint4-smoke-verify.php') $fixture
        if ($LASTEXITCODE -ne 0) { throw 'Database verification failed.' }
    } finally {
        Pop-Location
    }
} finally {
    $stopError = $null
    try {
        if ($server -and -not $server.HasExited) {
            Stop-Process -InputObject $server -ErrorAction Stop
            Wait-Process -InputObject $server -Timeout 5 -ErrorAction Stop
        }
    } catch {
        $stopError = "Could not stop the temporary Laravel server: $($_.Exception.Message)"
    }
    $cleanupError = $null
    try {
        $resolved = [IO.Path]::GetFullPath($runDir)
        if ($resolved.StartsWith($tmpRoot, [StringComparison]::OrdinalIgnoreCase) -and
            [IO.Path]::GetFileName($resolved).StartsWith('assetflow-sprint4-smoke-') -and
            (Test-Path -LiteralPath $resolved)) {
            Remove-Item -LiteralPath $resolved -Recurse -Force
        }
    } catch {
        $cleanupError = "Could not remove temporary test files: $($_.Exception.Message)"
    }
    if ($stopError -and $cleanupError) { throw "$stopError $cleanupError" }
    if ($stopError) { throw $stopError }
    if ($cleanupError) { throw $cleanupError }
}
