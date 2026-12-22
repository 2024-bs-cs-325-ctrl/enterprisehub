// Checks run by verify-auth.ps1 against the temporary auth-enabled instance.
const port = process.env.EH_AUTH_PORT;
const base = `mongodb://%s127.0.0.1:${port}/%s?directConnection=true`;
const uri = (cred, db, src) => `mongodb://${cred}127.0.0.1:${port}/${db}?directConnection=true${src ? '&authSource=' + src : ''}`;
const enc = encodeURIComponent;
let pass = 0, fail = 0;
function check(name, fn) {
    let ok = false, detail = '';
    try { ok = fn(); } catch (e) { detail = e.codeName || e.message; }
    ok ? pass++ : fail++;
    print(`${ok ? 'PASS' : 'FAIL'}  ${name}${detail && !ok ? '  (' + detail + ')' : ''}`);
}
const denied = (fn) => { try { fn(); return false; } catch (e) { return /Unauthorized|not authorized|requires authentication|AuthenticationFailed/i.test(e.codeName + ' ' + e.message); } };

const anon = new Mongo(uri('', 'enterprisehub')).getDB('enterprisehub');
const app = new Mongo(uri(`enterprisehub_app:${enc(process.env.EH_APP_PASSWORD)}@`, 'enterprisehub', 'enterprisehub')).getDB('enterprisehub');
const adm = new Mongo(uri(`ehAdmin:${enc(process.env.EH_ADMIN_PASSWORD)}@`, 'admin', 'admin')).getDB('enterprisehub');

check('anonymous client cannot read', () => denied(() => anon.tenants.findOne()));
check('anonymous client cannot write', () => denied(() => anon.tenants.insertOne({ x: 1 })));
check('wrong password is rejected', () => denied(() => new Mongo(uri('enterprisehub_app:wrong@', 'enterprisehub', 'enterprisehub')).getDB('enterprisehub').tenants.findOne()));
check('admin can create a collection (schema scripts)', () => adm.createCollection('authprobe').ok === 1);
check('app user: insert', () => app.authprobe.insertOne({ a: 1 }).acknowledged);
check('app user: find', () => app.authprobe.findOne({ a: 1 }).a === 1);
check('app user: update', () => app.authprobe.updateOne({ a: 1 }, { $set: { a: 2 } }).modifiedCount === 1);
check('app user: delete', () => app.authprobe.deleteOne({ a: 2 }).deletedCount === 1);
check('app user: list collection names', () => app.runCommand({ listCollections: 1, nameOnly: true }).cursor.firstBatch.some((c) => c.name === 'authprobe'));   // same command as Database::collectionNames()
check('app user: transaction', () => { const s = app.getMongo().startSession(); s.startTransaction(); s.getDatabase('enterprisehub').authprobe.insertOne({ t: 1 }); s.commitTransaction(); return app.authprobe.countDocuments({ t: 1 }) === 1; });
check('app user cannot drop a collection', () => denied(() => app.authprobe.drop()));
check('app user cannot drop the database', () => denied(() => app.dropDatabase()));
check('app user cannot change validators (collMod)', () => denied(() => app.runCommand({ collMod: 'authprobe', validator: {} })));
check('app user cannot create indexes', () => denied(() => app.authprobe.createIndex({ z: 1 })));
check('app user cannot create users', () => denied(() => app.createUser({ user: 'x', pwd: 'xxxxxxxxxxxx', roles: [] })));
check('app user cannot grant itself roles', () => denied(() => app.grantRolesToUser('enterprisehub_app', [{ role: 'root', db: 'admin' }])));
check('app user cannot read another database', () => denied(() => app.getSiblingDB('other').things.findOne()));
check('app user cannot write another database', () => denied(() => app.getSiblingDB('other').things.insertOne({ x: 1 })));
check('app user cannot shut down the server', () => denied(() => app.getSiblingDB('admin').runCommand({ shutdown: 1 })));
check('backup user can read the application database (mongodump)', () => { const b = new Mongo(uri(`enterprisehub_backup:${enc(process.env.EH_APP_PASSWORD + '-bk')}@`, 'admin', 'admin')).getDB('enterprisehub'); return b.authprobe.countDocuments() >= 0; });
check('backup user cannot write', () => denied(() => new Mongo(uri(`enterprisehub_backup:${enc(process.env.EH_APP_PASSWORD + '-bk')}@`, 'admin', 'admin')).getDB('enterprisehub').authprobe.insertOne({ x: 1 })));
adm.authprobe.drop();
print(`\n${pass} passed, ${fail} failed`);
if (fail) process.exitCode = 1;
