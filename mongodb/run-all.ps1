# =============================================================================
# EnterpriseHub - run every MongoDB script in order.
#
#   powershell -ExecutionPolicy Bypass -File mongodb\run-all.ps1            # setup + demos + tests
#   powershell -ExecutionPolicy Bypass -File mongodb\run-all.ps1 -Scale 5   # bigger data set
#   powershell -ExecutionPolicy Bypass -File mongodb\run-all.ps1 -Only tests
#
# mongosh is taken from PATH, $env:EH_MONGOSH, or %USERPROFILE%\mongodb\bin.
# With access control on, connect as the admin: pass -Uri or set $env:EH_MONGO_URI to
#   mongodb://ehAdmin:<pwd>@127.0.0.1:27017/enterprisehub?replicaSet=rs0&authSource=admin
# =============================================================================
param(
    [string]$Uri = $(if ($env:EH_MONGO_URI) { $env:EH_MONGO_URI } else { "mongodb://127.0.0.1:27017/?replicaSet=rs0" }),
    [double]$Scale = 1,
    [ValidateSet("all", "setup", "demo", "tests")] [string]$Only = "all"
)
$ErrorActionPreference = "Stop"
$here = Split-Path -Parent $MyInvocation.MyCommand.Path

$mongosh = $env:EH_MONGOSH
if (-not $mongosh) { $cmd = Get-Command mongosh -ErrorAction SilentlyContinue; if ($cmd) { $mongosh = $cmd.Source } }
if (-not $mongosh) { $mongosh = Join-Path $env:USERPROFILE "mongodb\bin\mongosh.exe" }
if (-not (Test-Path $mongosh)) { throw "mongosh not found. Install it or set EH_MONGOSH." }

$steps = @()
if ($Only -in "all", "setup") { $steps += "01_collections.js", "02_indexes.js", "03_seed.js" }
if ($Only -in "all", "demo")  { $steps += "04_crud.js", "05_queries.js", "06_aggregations.js", "07_performance.js" }
if ($Only -in "all", "tests") { $steps += "08_tests.js" }

$env:EH_SCALE = "$Scale"
$failed = @()
foreach ($s in $steps) {
    Write-Host "`n################ $s ################" -ForegroundColor Cyan
    $t = Get-Date
    & $mongosh $Uri --quiet (Join-Path $here $s)
    if ($LASTEXITCODE -ne 0) { $failed += $s; Write-Host "!! $s exited with $LASTEXITCODE" -ForegroundColor Red }
    Write-Host ("   ({0:N1} s)" -f ((Get-Date) - $t).TotalSeconds) -ForegroundColor DarkGray
}
if ($failed.Count) { Write-Host "`nFAILED: $($failed -join ', ')" -ForegroundColor Red; exit 1 }
Write-Host "`nAll steps completed." -ForegroundColor Green
