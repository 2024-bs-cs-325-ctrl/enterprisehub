# EnterpriseHub - verify MongoDB authentication + least privilege on a THROWAWAY instance.
# Starts a temporary mongod (port 27018, empty data dir, --keyFile => access control on),
# creates the users with 09_security.js, then checks what each identity can and cannot do.
# The instance and its files are removed at the end. The real server (27017) is not touched.
#
#   powershell -ExecutionPolicy Bypass -File mongodb\security\verify-auth.ps1
$ErrorActionPreference = 'Stop'
$bin = if ($env:EH_MONGO_BIN) { $env:EH_MONGO_BIN } else { Join-Path $env:USERPROFILE 'mongodb\bin' }
$here = Split-Path -Parent $MyInvocation.MyCommand.Path
$root = Split-Path -Parent $here
$tmp = Join-Path ([IO.Path]::GetTempPath()) ('eh-authtest-' + [Guid]::NewGuid().ToString('N').Substring(0, 8))
New-Item -ItemType Directory -Force (Join-Path $tmp 'db') | Out-Null
$port = 27018

# keyfile: random base64 (6..1024 chars), same generator as new-keyfile.ps1
$bytes = New-Object byte[] 756; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
$key = Join-Path $tmp 'keyfile'
[IO.File]::WriteAllText($key, [Convert]::ToBase64String($bytes))

# random passwords for the test only
function New-Pwd { $b = New-Object byte[] 18; [Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($b); return [Convert]::ToBase64String($b) -replace '[+/=]', 'x' }
$env:EH_ADMIN_PASSWORD = New-Pwd
$env:EH_APP_PASSWORD = New-Pwd

$mongod = Start-Process -FilePath (Join-Path $bin 'mongod.exe') -PassThru -WindowStyle Hidden -ArgumentList @(
    '--dbpath', (Join-Path $tmp 'db'), '--port', $port, '--bind_ip', '127.0.0.1', '--replSet', 'rsauth', '--keyFile', $key,
    '--logpath', (Join-Path $tmp 'mongod.log'))
try {
    $sh = Join-Path $bin 'mongosh.exe'
    Start-Sleep -Seconds 4
    & $sh --quiet "mongodb://127.0.0.1:$port/?directConnection=true" --eval "rs.initiate({ _id: 'rsauth', members: [{ _id: 0, host: '127.0.0.1:$port' }] }).ok" | Out-Null
    Start-Sleep -Seconds 6
    Write-Host '--- 09_security.js (localhost exception -> first user) ---'
    & $sh --quiet "mongodb://127.0.0.1:$port/?directConnection=true" (Join-Path $root '09_security.js')
    Write-Host '--- checks ---'
    $env:EH_AUTH_PORT = "$port"
    & $sh --quiet --nodb (Join-Path $here 'auth-checks.js')
    $code = $LASTEXITCODE
} finally {
    Stop-Process -Id $mongod.Id -Force -ErrorAction SilentlyContinue
    Start-Sleep -Seconds 2
    Remove-Item -Recurse -Force $tmp -ErrorAction SilentlyContinue
    Remove-Item Env:EH_ADMIN_PASSWORD, Env:EH_APP_PASSWORD -ErrorAction SilentlyContinue
}
exit $code
