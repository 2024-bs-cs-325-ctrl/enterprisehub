# =============================================================================
# Start a local MongoDB development server as a single-node replica set (rs0).
# A replica set is required for multi-document transactions.
#
#   powershell -ExecutionPolicy Bypass -File mongodb\start-server.ps1
#
# Uses the portable layout %USERPROFILE%\mongodb\{bin,data\db,log}; override
# with -MongoHome. If MongoDB is installed as a Windows service instead, add
#   replication:
#     replSetName: rs0
# to its mongod.cfg, restart the service, and run this script with -InitOnly.
# =============================================================================
param([string]$MongoHome = (Join-Path $env:USERPROFILE "mongodb"), [switch]$InitOnly)
$ErrorActionPreference = "Stop"
$mongod = Join-Path $MongoHome "bin\mongod.exe"
$mongosh = Join-Path $MongoHome "bin\mongosh.exe"
if (-not (Test-Path $mongosh)) { $mongosh = (Get-Command mongosh).Source }

if (-not $InitOnly) {
    $listening = Get-NetTCPConnection -LocalPort 27017 -State Listen -ErrorAction SilentlyContinue
    if ($listening) { Write-Host "Something is already listening on 27017 - not starting another server." }
    else {
        New-Item -ItemType Directory -Force (Join-Path $MongoHome "data\db"), (Join-Path $MongoHome "log") | Out-Null
        $cfg = Join-Path $MongoHome "mongod.cfg"
        if (-not (Test-Path $cfg)) {
            $h = $MongoHome -replace '\\', '/'
            @"
storage:
  dbPath: $h/data/db
systemLog:
  destination: file
  path: $h/log/mongod.log
  logAppend: true
net:
  bindIp: 127.0.0.1
  port: 27017
replication:
  replSetName: rs0
"@ | Set-Content -Encoding ascii $cfg
        }
        Start-Process -FilePath $mongod -ArgumentList "--config", "`"$cfg`"" -WindowStyle Hidden
        Write-Host "mongod started (config $cfg). Waiting for it to accept connections..."
        for ($i = 0; $i -lt 30; $i++) {
            Start-Sleep -Milliseconds 500
            if (Get-NetTCPConnection -LocalPort 27017 -State Listen -ErrorAction SilentlyContinue) { break }
        }
    }
}
& $mongosh "mongodb://127.0.0.1:27017" --quiet --eval @'
// hello needs no login, so this also works once access control (keyFile) is on
let h = db.hello();
for (let i = 0; i < 40 && h.setName && !h.isWritablePrimary; i++) { sleep(250); h = db.hello(); }
if (h.setName) { print('replica set', h.setName, 'is up; primary =', h.isWritablePrimary); }
else {
  rs.initiate({ _id: 'rs0', members: [{ _id: 0, host: '127.0.0.1:27017' }] });
  for (let i = 0; i < 40 && !db.hello().isWritablePrimary; i++) sleep(250);
  print('replica set rs0 initiated; primary =', db.hello().isWritablePrimary);
}
'@
