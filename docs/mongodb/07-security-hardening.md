# EnterpriseHub on MongoDB — Security hardening (authentication + least privilege)

## 1. Threats addressed

| Threat | Control |
|---|---|
| Anyone on the machine connects to MongoDB with no password | `--keyFile` (replica-set keyfile) turns on access control: every client must authenticate (SCRAM-SHA-256). The server also binds to `127.0.0.1` only. |
| A bug or injection in the PHP app drops data or changes validators | The app connects as `enterprisehub_app` with the custom role **`ehApp`**, which allows only `find / insert / update / remove` (plus `listCollections`) on the `enterprisehub` database. It has no `dropCollection`, `dropDatabase`, `collMod`, `createIndex`, `createUser`, other databases, or server commands. |
| The backup feature needs wide read rights | The built-in `backup` role can read **every** database, so it belongs to a separate user, `enterprisehub_backup`, which is used only by `mongodump` (config key `backup_uri`). |
| Schema changes (validators, indexes, views) | Done as `ehAdmin` (root) from the scripts 01/02; never from the application. |
| Credentials leaking through the repository | Passwords are read from environment variables by `09_security.js`; connection strings live only in `app/Config/database.local.php`, which is git-ignored. |
| One company reading another's data | Unchanged and still applies: application-level tenancy (`tenantId` from the session in every query, and every index starts with `tenantId`). MongoDB has no row-level security, so this layer is the application's job. See `02-database-design.md` §2. |

## 2. Files

| File | Purpose |
|---|---|
| `mongodb/09_security.js` | Creates `ehAdmin` (through the localhost exception), the `ehApp` role, `enterprisehub_app` and `enterprisehub_backup`. Safe to re-run. |
| `mongodb/security/new-keyfile.ps1` | Generates the keyfile (756 random bytes, base64) and restricts it to the current user (`icacls`). |
| `mongodb/security/verify-auth.ps1` | Starts a **temporary** mongod (port 27018, empty data directory, `--keyFile`), runs `09_security.js`, then runs `auth-checks.js`. Everything is removed afterwards. |
| `mongodb/security/auth-checks.js` | 21 checks of what each identity can and cannot do. |
| `app/Services/Platform/BackupService.php` | Uses `database.backup_uri` for mongodump when it is set. |

## 3. Verification result (2026-12-22)

`powershell -ExecutionPolicy Bypass -File mongodb\security\verify-auth.ps1` → **21 passed, 0 failed**:

* An anonymous client cannot read or write, and a wrong password is rejected.
* The admin can create collections.
* The app user can insert, find, update, delete, list collection names and run a multi-document transaction. Listing collection names (`listCollections`) was added after a review found that company deletion and the per-company backup export call it.
* The app user **cannot**:
  * drop a collection or the database
  * run `collMod` (change validators)
  * create indexes or users
  * grant itself `root`
  * read or write another database
  * shut down the server
* The backup user can read the application database but cannot write.

The first run found a real weakness: giving the app user the built-in `backup` role let it read *other* databases ("app user cannot read another database" failed). The role was moved to the separate backup user and the check passes.

## 4. Switching the development server to authenticated mode

**Status: done on 2026-12-22.** The development server (27017) runs with `keyFile` access control:
- anonymous access is denied
- the app connects as `enterprisehub_app`
- backups connect as `enterprisehub_backup`
- every suite passes against it: 104 DB, 55 + 73 + 95 API, 66 browser

The generated passwords are stored only in `%USERPROFILE%\mongodb\credentials.txt` (readable by its owner only) and in the git-ignored `database.local.php`. Backups of the previous settings: `mongod.cfg.bak-before-auth` and `database.local.php.bak-before-auth` in `%USERPROFILE%\mongodb`.

Since then, run the mongosh scripts as the admin:
- `$env:EH_MONGO_URI = '<ehAdmin URI from credentials.txt>'; powershell -File mongodb\run-all.ps1`
- or `mongosh "<ehAdmin URI>" mongodb\08_tests.js`

`start-server.ps1` works unchanged; it probes the replica set with `db.hello()`, which needs no login.

The steps used (to repeat on another machine):

```powershell
# 1. keyfile
powershell -ExecutionPolicy Bypass -File mongodb\security\new-keyfile.ps1
# 2. users: run BEFORE enabling auth (or after, through the localhost exception)
$env:EH_ADMIN_PASSWORD = '<strong password>'; $env:EH_APP_PASSWORD = '<strong password>'; $env:EH_BACKUP_PASSWORD = '<strong password>'
mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb\09_security.js
# 3. add to %USERPROFILE%\mongodb\mongod.cfg
#      security:
#        keyFile: C:/Users/<you>/mongodb/keyfile
#    then restart mongod (stop the process, run start-server.ps1)
# 4. app/Config/database.local.php
#      'uri'        => 'mongodb://enterprisehub_app:<pwd>@127.0.0.1:27017/?replicaSet=rs0&authSource=enterprisehub',
#      'backup_uri' => 'mongodb://enterprisehub_backup:<pwd>@127.0.0.1:27017/?replicaSet=rs0&authSource=admin',
# 5. the mongosh scripts (01–08) then run as the admin:
#      mongosh "mongodb://ehAdmin:<pwd>@127.0.0.1:27017/enterprisehub?replicaSet=rs0&authSource=admin" mongodb\08_tests.js
```

Percent-encode special characters in passwords inside URIs.

## 5. Other measures already in place

* Network: `bindIp: 127.0.0.1`, so the server is not reachable from the network.
* Schema validation runs with `validationAction: "error"` on every collection, so even a privileged mistake cannot insert a malformed document.
* The application side:
  * CSRF tokens on every write
  * a CSP of `script-src 'self'` (no inline scripts)
  * RBAC checked on the server for every API route and page
  * login throttling (TTL collection `loginAttempts`)
  * password hashing with `password_hash`
  * a field-level audit trail (`auditLogs`) that never stores password hashes
