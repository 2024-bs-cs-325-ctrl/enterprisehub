<?php
declare(strict_types=1);

namespace App\Services\Platform;

use App\Core\Config;
use App\Core\Database;
use App\Core\HttpException;
use App\Core\TenantContext;
use App\Services\ActivityLogger;
use MongoDB\BSON\Document;
use MongoDB\BSON\ObjectId;
use RuntimeException;
use Throwable;

/**
 * Backups, kept in storage/backups (outside the web root):
 *
 *  - full    mongodump --archive --gzip of the whole database: a consistent,
 *            restorable copy (restore: mongorestore --archive=<file> --gzip --drop).
 *  - tenant  export of ONE company: every document with its tenantId, plus the
 *            tenant document itself, as gzip'd canonical Extended JSON lines
 *            ({"collection": …, "doc": {…}}) — portable, type-preserving
 *            (ObjectId, Decimal128, dates) and readable.
 *
 * Each run is recorded in the backups collection (success or failure).
 */
final class BackupService
{
    private Database $db;
    private string $dir;

    public function __construct()
    {
        $this->db = Database::instance();
        $this->dir = STORAGE_PATH . '/backups';
        if (!is_dir($this->dir) && !mkdir($this->dir, 0770, true) && !is_dir($this->dir)) {
            throw new RuntimeException('Cannot create storage/backups');
        }
    }

    public function list(): array
    {
        $rows = $this->db->aggregate('backups', [
            ['$sort' => ['createdAt' => -1]], ['$limit' => 100],
            ['$lookup' => ['from' => 'tenants', 'localField' => 'tenantId', 'foreignField' => '_id', 'as' => 't', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$lookup' => ['from' => 'platformAdmins', 'localField' => 'adminId', 'foreignField' => '_id', 'as' => 'a', 'pipeline' => [['$project' => ['name' => 1]]]]],
            ['$set' => ['companyName' => ['$first' => '$t.name'], 'adminName' => ['$first' => '$a.name']]],
            ['$project' => ['t' => 0, 'a' => 0]],
        ]);
        return array_map(function ($b) {
            $row = Database::plain($b);
            $row['fileName'] = basename($b['file']);
            $row['available'] = $b['status'] === 'success' && is_file($this->path($b['file']));
            unset($row['file']);
            return $row;
        }, $rows);
    }

    public function create(string $scope, ?string $tenantId): array
    {
        $tenant = null;
        if ($scope === 'tenant') {
            $oid = Database::id((string)$tenantId) ?? throw HttpException::notFound('Company');
            $tenant = $this->db->findById('tenants', $oid, [], ['projection' => ['name' => 1, 'slug' => 1]]) ?? throw HttpException::notFound('Company');
        }
        @set_time_limit(600);
        $stamp = date('Ymd-His');
        $file = $scope === 'full' ? "full-{$this->db->name()}-$stamp.archive.gz" : "tenant-{$tenant['slug']}-$stamp.jsonl.gz";
        $started = microtime(true);
        $status = 'success';
        $message = null;
        try {
            if ($scope === 'full') {
                $this->dumpFull($file);
            } else {
                $message = $this->exportTenant($tenant['_id'], $file);
            }
            $message = ($message ? "$message; " : '') . sprintf('took %.1f s', microtime(true) - $started);
        } catch (Throwable $e) {
            $status = 'failed';
            $message = mb_substr($e->getMessage(), 0, 500);
            @unlink($this->path($file));
        }
        $doc = [
            'adminId' => TenantContext::adminId(), 'scope' => $scope, 'tenantId' => $tenant['_id'] ?? null, 'file' => $file,
            'sizeBytes' => is_file($this->path($file)) ? filesize($this->path($file)) : null, 'status' => $status,
            'message' => $message, 'createdAt' => Database::now(),
        ];
        $id = $this->db->insertOne('backups', $doc);
        ActivityLogger::log("backup.$status", ($scope === 'full' ? 'Full database backup' : "Backup of company \"{$tenant['name']}\"")
            . ($status === 'success' ? " created ($file)" : " failed: $message"), 'backup', $id);
        if ($status === 'failed') {
            throw new HttpException(500, "The backup failed: $message");
        }
        return Database::plain($doc + ['_id' => $id]);
    }

    /** @return array{path:string, name:string} for an authenticated download */
    public function file(string $id): array
    {
        $oid = Database::id($id) ?? throw HttpException::notFound('Backup');
        $b = $this->db->findOne('backups', ['_id' => $oid, 'status' => 'success']) ?? throw HttpException::notFound('Backup');
        $path = $this->path($b['file']);
        if (!is_file($path)) {
            throw HttpException::notFound('Backup file');
        }
        ActivityLogger::log('backup.downloaded', "Backup {$b['file']} downloaded", 'backup', $oid);
        return ['path' => $path, 'name' => basename($b['file'])];
    }

    public function delete(string $id): void
    {
        $oid = Database::id($id) ?? throw HttpException::notFound('Backup');
        $b = $this->db->findById('backups', $oid) ?? throw HttpException::notFound('Backup');
        @unlink($this->path($b['file']));
        $this->db->deleteOne('backups', ['_id' => $oid]);
        ActivityLogger::log('backup.deleted', "Backup {$b['file']} deleted", 'backup', $oid);
    }

    // ------------------------------------------------------------------ work

    private function dumpFull(string $file): void
    {
        $bin = (string)Config::get('database.mongodump', '');
        if ($bin === '' || !is_file($bin)) {
            throw new RuntimeException('mongodump was not found. Install MongoDB Database Tools and set "mongodump" in app/Config/database.local.php.');
        }
        $cmd = sprintf('%s --uri=%s --db=%s --archive=%s --gzip --quiet 2>&1',
            escapeshellarg($bin), escapeshellarg((string)(Config::get('database.backup_uri') ?: Config::get('database.uri'))), escapeshellarg($this->db->name()), escapeshellarg($this->path($file)));
        exec($cmd, $out, $code);
        if ($code !== 0) {
            throw new RuntimeException('mongodump exited with ' . $code . ': ' . implode(' ', array_slice($out, -3)));
        }
    }

    private function exportTenant(ObjectId $tid, string $file): string
    {
        $gz = gzopen($this->path($file), 'wb6') ?: throw new RuntimeException('Cannot write the backup file');
        $line = fn(string $coll, array $doc) => gzwrite($gz, '{"collection":' . json_encode($coll) . ',"doc":' . Document::fromPHP($doc)->toCanonicalExtendedJSON() . "}\n");
        $total = 0;
        $colls = 0;
        try {
            $line('tenants', $this->db->findById('tenants', $tid));
            foreach ($this->db->collectionNames() as $coll) {
                $n = 0;
                $last = null;
                do {    // keyset pagination by _id keeps memory flat for large companies
                    $batch = $this->db->find($coll, ['tenantId' => $tid] + ($last ? ['_id' => ['$gt' => $last]] : []), ['sort' => ['_id' => 1], 'limit' => 2000]);
                    foreach ($batch as $doc) {
                        $line($coll, $doc);
                        $last = $doc['_id'];
                    }
                    $n += count($batch);
                } while (count($batch) === 2000);
                $total += $n;
                $colls += $n > 0 ? 1 : 0;
            }
        } finally {
            gzclose($gz);
        }
        return "$total documents from $colls collections";
    }

    private function path(string $file): string
    {
        return $this->dir . '/' . basename($file);      // never leave storage/backups
    }
}
