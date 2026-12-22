// =============================================================================
// EnterpriseHub — 09_security.js
// Authentication + least-privilege authorisation (run ONCE per deployment, against
// a mongod started with --keyFile, which turns on access control).
//
// Users:
//   ehAdmin            root, for maintenance (schema scripts 01/02, restores). Never used by the app.
//   enterprisehub_app  the PHP application: custom role ehApp = find/insert/update/remove on the
//                      enterprisehub collections + views, NOTHING else (no drop, no collMod,
//                      no createUser, no other database).
//   enterprisehub_backup  built-in backup role, used ONLY by mongodump (config key backup_uri).
//
// Passwords are read from the environment — never written in a file:
//   $env:EH_ADMIN_PASSWORD = '…'; $env:EH_APP_PASSWORD = '…'
//   mongosh "mongodb://127.0.0.1:27017/?replicaSet=rs0" mongodb/09_security.js        (localhost exception: first user)
// Re-running is safe: existing users/roles are updated, not duplicated.
// =============================================================================

const DB = (typeof process !== 'undefined' && process.env.EH_DB) || 'enterprisehub';
const adminPwd = process.env.EH_ADMIN_PASSWORD;
const appPwd = process.env.EH_APP_PASSWORD;
if (!adminPwd || !appPwd || adminPwd.length < 12 || appPwd.length < 12) {
    throw new Error('Set EH_ADMIN_PASSWORD and EH_APP_PASSWORD (12+ characters each) in the environment first.');
}
const admin = db.getSiblingDB('admin');

// 1) administrator (created first, through the localhost exception)
// (the localhost exception allows createUser but not usersInfo, so try to create and accept "exists")
try {
    admin.createUser({ user: 'ehAdmin', pwd: adminPwd, roles: [{ role: 'root', db: 'admin' }] });
    print('created user ehAdmin (root)');
} catch (e) {
    if (!/already exists|requires authentication|not authorized/i.test(e.message)) throw e;
    print('ehAdmin exists');
}
// after the first user exists, everything else needs authentication
if (!db.runCommand({ connectionStatus: 1 }).authInfo.authenticatedUsers.length) {
    admin.auth('ehAdmin', adminPwd);
}

// 2) least-privilege role for the application
const actions = ['find', 'insert', 'update', 'remove'];
const privileges = [
    // every collection of the application database; listCollections lets the app enumerate
    // collection names (company deletion, per-company backup export)
    { resource: { db: DB, collection: '' }, actions: [...actions, 'listCollections'] },
    { resource: { db: DB, collection: 'system.views' }, actions: ['find'] },   // read view definitions (vw_*)
];
const target = db.getSiblingDB(DB);
if (target.getRole('ehApp')) {
    target.updateRole('ehApp', { privileges, roles: [] });
    print('updated role ehApp');
} else {
    target.createRole({ role: 'ehApp', privileges, roles: [] });
    print('created role ehApp: ' + actions.join(', ') + ' on ' + DB + '.*');
}

// 3) application user — defined in the application database
const roles = [{ role: 'ehApp', db: DB }];
if (target.getUser('enterprisehub_app')) {
    target.updateUser('enterprisehub_app', { pwd: appPwd, roles });
    print('updated user enterprisehub_app');
} else {
    target.createUser({ user: 'enterprisehub_app', pwd: appPwd, roles, mechanisms: ['SCRAM-SHA-256'] });
    print('created user enterprisehub_app (ehApp only)');
}
// 4) backup user — only for mongodump (the built-in backup role can read every database, so it is NOT given to the app user)
const bkPwd = process.env.EH_BACKUP_PASSWORD || appPwd + '-bk';
if (admin.getUser('enterprisehub_backup')) { admin.updateUser('enterprisehub_backup', { pwd: bkPwd, roles: [{ role: 'backup', db: 'admin' }] }); print('updated user enterprisehub_backup'); }
else { admin.createUser({ user: 'enterprisehub_backup', pwd: bkPwd, roles: [{ role: 'backup', db: 'admin' }] }); print('created user enterprisehub_backup (backup, used only by mongodump)'); }

print('\nApplication connection string (put it in app/Config/database.local.php, never in git):');
print(`  uri:        mongodb://enterprisehub_app:<password>@127.0.0.1:27017/?replicaSet=rs0&authSource=${DB}`);
print('  backup_uri: mongodb://enterprisehub_backup:<password>@127.0.0.1:27017/?replicaSet=rs0&authSource=admin');
