# Installing EnterpriseHub (MongoDB edition)

## Requirements

| Component | Version used | Notes |
|---|---|---|
| PHP | 8.2+ (tested with 8.4, XAMPP) | extensions: `mongodb` (tested 2.6.0), `mbstring`, `openssl`, `json` |
| MongoDB Community Server | 9.0 (tested 9.0.9) | **must run as a replica set**, because the app uses multi-document transactions |
| mongosh | 2.x | runs the scripts in `mongodb/` |
| MongoDB Database Tools | optional | `mongodump`, used by the platform backup feature |
| Browser | any current browser | Chrome is needed only for `tests/browser/ui_smoke.js` |

No Composer packages are needed: the app uses the low-level `MongoDB\Driver` API of the extension.

## 1. MongoDB as a single-node replica set

`%USERPROFILE%\mongodb\mongod.cfg`:

```yaml
storage:
  dbPath: C:/Users/<you>/mongodb/data
systemLog:
  destination: file
  path: C:/Users/<you>/mongodb/log/mongod.log
  logAppend: true
net:
  bindIp: 127.0.0.1
  port: 27017
replication:
  replSetName: rs0
```

```powershell
powershell -ExecutionPolicy Bypass -File mongodb\start-server.ps1    # starts mongod and runs rs.initiate() the first time
```

## 2. PHP mongodb extension (Windows/XAMPP)

1. Download `php_mongodb.dll` matching your PHP version, thread safety (TS) and architecture (x64) from PECL or the mongo-php-driver GitHub releases.
2. Copy it to `C:\xampp\php\ext`.
3. Add `extension=mongodb` to `php.ini`.
4. Restart Apache. Check with `php -m | findstr mongodb`.

## 3. Create the database

Collections and validators, the 5 views, all indexes, and reference data:

```powershell
php database/install.php                       # reference data + super admin only
php database/install.php --demo                # + the two demo companies (about 244k documents at scale 1)
php database/install.php --demo --scale=5      # bigger data set, as used for the performance tests
```

If access control is already on, pass the admin login for the scripts and keep the app on its own login: `php database/install.php --uri="<ehAdmin URI>" --app-uri="<enterprisehub_app URI>" --backup-uri="<enterprisehub_backup URI>"`. Without `--app-uri`, the existing app login in `database.local.php` is kept. The installer writes `app/Config/database.local.php`, which holds the URI, the database name and the mongodump path. This file is git-ignored. To run the scripts on their own instead, use `powershell -ExecutionPolicy Bypass -File mongodb\run-all.ps1`.

## 4. Serve the application

* **XAMPP / Apache:** put the folder under `htdocs` (or use a virtual host) and open `/public`. `public/.htaccess` routes every request through `index.php`.
* **PHP built-in server:** run `php -S 127.0.0.1:8090 -t public dev/router.php`, then open http://127.0.0.1:8090.

## 5. Log in (demo data)

| Who | Company code | E-mail | Password |
|---|---|---|---|
| Super administrator | *(none: use `/platform/login`)* | admin@enterprisehub.local | Admin@12345 |
| Nimbus Electronics (premium) company admin | `nimbus` | admin@nimbus.test | Demo@12345 |
| Role users | `nimbus` or `indus` | hr@, accounts@, sales@, store@, purchase@, employee@ followed by `<code>.test` | Demo@12345 |

`karachi-foods` is registered but still *pending*, so the super administrator can demonstrate approving it.

## 6. Production hardening

Turn on MongoDB authentication and use the least-privilege application user. The steps are in [mongodb/07-security-hardening.md](mongodb/07-security-hardening.md) §4. Change the demo passwords and serve the site over HTTPS. HTTPS lets the session cookie's `secure` flag apply.
