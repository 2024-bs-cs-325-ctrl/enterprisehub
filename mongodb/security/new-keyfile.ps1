# EnterpriseHub - create the replica-set keyfile that turns on access control.
# Writes %USERPROFILE%\mongodb\keyfile (756 random bytes, base64) unless it exists.
# Then add to mongod.cfg:   security:
#                             keyFile: C:/Users/<you>/mongodb/keyfile
# and restart mongod. See docs/mongodb/07-security-hardening.md for the full switch-over.
$ErrorActionPreference = 'Stop'
$path = if ($args.Count -gt 0) { $args[0] } else { Join-Path $env:USERPROFILE 'mongodb\keyfile' }
if (Test-Path $path) { Write-Host "Keyfile already exists: $path"; exit 0 }
$bytes = New-Object byte[] 756
[Security.Cryptography.RandomNumberGenerator]::Create().GetBytes($bytes)
[IO.File]::WriteAllText($path, [Convert]::ToBase64String($bytes))
# readable by the current user only
icacls $path /inheritance:r /grant:r "$($env:USERNAME):(R)" | Out-Null
Write-Host "Keyfile written: $path"
