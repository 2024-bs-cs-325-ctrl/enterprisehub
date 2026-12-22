<?php
declare(strict_types=1);

namespace App\Core;

use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use MongoDB\BSON\Decimal128;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;
use MongoDB\BSON\UTCDateTime;
use MongoDB\Driver\BulkWrite;
use MongoDB\Driver\Command;
use MongoDB\Driver\Cursor;
use MongoDB\Driver\Exception\BulkWriteException;
use MongoDB\Driver\Exception\CommandException;
use MongoDB\Driver\Exception\RuntimeException as DriverRuntimeException;
use MongoDB\Driver\Manager;
use MongoDB\Driver\Query;
use MongoDB\Driver\ReadConcern;
use MongoDB\Driver\ReadPreference;
use MongoDB\Driver\Session as DriverSession;
use MongoDB\Driver\WriteConcern;
use Throwable;

/**
 * MongoDB access layer built directly on the mongodb PHP extension
 * (Manager / Query / BulkWrite / Command / Session) — no Composer library.
 *
 *  - One Manager per request (it pools connections internally).
 *  - Every method joins the current transaction automatically, so services
 *    compose: a service that calls transaction() inside another transaction
 *    simply runs inside the outer one.
 *  - transaction() retries the whole unit on TransientTransactionError and
 *    the commit on UnknownTransactionCommitResult (MongoDB's documented
 *    retry protocol), with majority write concern and snapshot reads.
 *  - Driver write/command errors are rethrown as DbException with the server
 *    error code (11000 duplicate key, 121 document failed validation, …).
 *  - Documents come back as PHP arrays; BSON values (ObjectId, UTCDateTime,
 *    Decimal128) stay typed until plain() converts them for views/JSON.
 */
final class Database
{
    private const TYPE_MAP = ['root' => 'array', 'document' => 'array', 'array' => 'array'];

    private static ?Database $instance = null;
    private Manager $manager;
    private string $db;
    private ?DriverSession $session = null;

    private function __construct(array $c)
    {
        $this->manager = new Manager($c['uri'], ['appname' => 'EnterpriseHub', 'serverSelectionTimeoutMS' => 5000]);
        $this->db = $c['database'];
    }

    public static function instance(): self
    {
        return self::$instance ??= new self(Config::get('database'));
    }

    public function name(): string
    {
        return $this->db;
    }

    // ================================================================ reads

    /** @return list<array> */
    public function find(string $coll, array|object $filter = [], array $options = []): array
    {
        $cursor = $this->guard(fn() => $this->manager->executeQuery($this->ns($coll), new Query($filter, $options), $this->opts()));
        $cursor->setTypeMap(self::TYPE_MAP);
        return $cursor->toArray();
    }

    public function findOne(string $coll, array|object $filter, array $options = []): ?array
    {
        return $this->find($coll, $filter, ['limit' => 1] + $options)[0] ?? null;
    }

    public function findById(string $coll, ObjectId $id, array $extraFilter = [], array $options = []): ?array
    {
        return $this->findOne($coll, ['_id' => $id] + $extraFilter, $options);
    }

    /** Works inside transactions too (uses $count rather than the count command). */
    public function count(string $coll, array|object $filter = []): int
    {
        $r = $this->aggregate($coll, [['$match' => (object)$filter], ['$count' => 'n']]);
        return (int)($r[0]['n'] ?? 0);
    }

    public function exists(string $coll, array $filter): bool
    {
        return $this->findOne($coll, $filter, ['projection' => ['_id' => 1]]) !== null;
    }

    /** @return list<array> */
    public function aggregate(string $coll, array $pipeline, array $options = []): array
    {
        $cmd = ['aggregate' => $coll, 'pipeline' => $pipeline, 'cursor' => new \stdClass()] + $options;
        $cursor = $this->guard(fn() => $this->manager->executeCommand($this->db, new Command($cmd), $this->opts()));
        $cursor->setTypeMap(self::TYPE_MAP);
        return $cursor->toArray();
    }

    /** @return list<mixed> */
    public function distinct(string $coll, string $field, array|object $filter = []): array
    {
        $r = $this->aggregate($coll, [['$match' => (object)$filter], ['$group' => ['_id' => '$' . $field]], ['$sort' => ['_id' => 1]]]);
        return array_values(array_filter(array_column($r, '_id'), fn($v) => $v !== null));
    }

    // =============================================================== writes

    /** Inserts and returns the document's _id (generated when absent). */
    public function insertOne(string $coll, array $doc): mixed
    {
        $bulk = new BulkWrite(['ordered' => true]);
        $id = $bulk->insert($doc);
        $this->write($coll, $bulk);
        return $doc['_id'] ?? $id;
    }

    /** @return list<mixed> inserted ids in order */
    public function insertMany(string $coll, array $docs): array
    {
        if (!$docs) {
            return [];
        }
        $bulk = new BulkWrite(['ordered' => true]);
        $ids = [];
        foreach ($docs as $d) {
            $id = $bulk->insert($d);
            $ids[] = $d['_id'] ?? $id;
        }
        $this->write($coll, $bulk);
        return $ids;
    }

    /** @return array{matched:int, modified:int, upsertedId:mixed} */
    public function updateOne(string $coll, array|object $filter, array|object $update, array $options = []): array
    {
        return $this->update($coll, $filter, $update, ['multi' => false] + $options);
    }

    /** @return array{matched:int, modified:int, upsertedId:mixed} */
    public function updateMany(string $coll, array|object $filter, array|object $update, array $options = []): array
    {
        return $this->update($coll, $filter, $update, ['multi' => true] + $options);
    }

    public function deleteOne(string $coll, array|object $filter): int
    {
        $bulk = new BulkWrite();
        $bulk->delete($filter, ['limit' => 1]);
        return (int)$this->write($coll, $bulk)->getDeletedCount();
    }

    public function deleteMany(string $coll, array|object $filter): int
    {
        $bulk = new BulkWrite();
        $bulk->delete($filter, ['limit' => 0]);
        return (int)$this->write($coll, $bulk)->getDeletedCount();
    }

    /**
     * Atomic read-modify-write (findAndModify). $options: new (default true),
     * upsert, sort, fields. Returns the document after (or before) the update.
     */
    public function findOneAndUpdate(string $coll, array|object $filter, array|object $update, array $options = []): ?array
    {
        $cmd = ['findAndModify' => $coll, 'query' => (object)$filter, 'update' => $update, 'new' => $options['new'] ?? true];
        foreach (['upsert', 'sort', 'fields', 'arrayFilters'] as $k) {
            if (isset($options[$k])) {
                $cmd[$k] = $options[$k];
            }
        }
        $r = $this->command($cmd);
        return $r['value'] ?? null;
    }

    /** @return list<string> names of the real collections (no views, no system.*) */
    public function collectionNames(): array
    {
        $cursor = $this->guard(fn() => $this->manager->executeCommand($this->db,
            new Command(['listCollections' => 1, 'nameOnly' => true, 'filter' => ['type' => 'collection']]), $this->opts()));
        $cursor->setTypeMap(self::TYPE_MAP);
        $names = array_column($cursor->toArray(), 'name');
        sort($names);
        return array_values(array_filter($names, fn($n) => !str_starts_with($n, 'system.')));
    }

    /**
     * Runs a database command and returns its first result document. (For
     * cursor-returning commands the driver iterates the batch, so this is the
     * first result row — use aggregate()/collectionNames() for those.)
     */
    public function command(array $command): array
    {
        $cursor = $this->guard(fn() => $this->manager->executeCommand($this->db, new Command($command), $this->opts()));
        $cursor->setTypeMap(self::TYPE_MAP);
        return $cursor->toArray()[0] ?? [];
    }

    /**
     * Next document number for a tenant, e.g. nextNumber($tid, 'SO') → "SO-000042".
     * Atomic ($inc on one counters document); inside a transaction an aborted
     * unit also rolls the counter back, so committed numbers have no gaps.
     */
    public function nextNumber(ObjectId $tenantId, string $code, int $pad = 6): string
    {
        $doc = $this->findOneAndUpdate('counters', ['_id' => $tenantId . ':' . $code], ['$inc' => ['seq' => 1]], ['upsert' => true]);
        return $code . '-' . str_pad((string)$doc['seq'], $pad, '0', STR_PAD_LEFT);
    }

    // ========================================================= transactions

    public function inTransaction(): bool
    {
        return $this->session !== null && $this->session->isInTransaction();
    }

    /**
     * Run $fn as one ACID unit. Nested calls join the outer transaction.
     * Business exceptions abort and propagate; transient errors retry.
     */
    public function transaction(callable $fn, int $maxAttempts = 3): mixed
    {
        if ($this->inTransaction()) {
            return $fn($this);
        }
        $attempt = 0;
        while (true) {
            $attempt++;
            $this->session = $this->manager->startSession(['causalConsistency' => true]);
            try {
                $this->session->startTransaction([
                    'readConcern'    => new ReadConcern(ReadConcern::SNAPSHOT),
                    'writeConcern'   => new WriteConcern(WriteConcern::MAJORITY),
                    'readPreference' => new ReadPreference(ReadPreference::PRIMARY),
                ]);
                $result = $fn($this);
                $this->commitWithRetry();
                return $result;
            } catch (Throwable $e) {
                if ($this->session->isInTransaction()) {
                    try { $this->session->abortTransaction(); } catch (Throwable) { /* already aborted */ }
                }
                if ($attempt < $maxAttempts && self::hasLabel($e, 'TransientTransactionError')) {
                    continue;
                }
                throw $e;
            } finally {
                $this->session->endSession();
                $this->session = null;
            }
        }
    }

    private function commitWithRetry(): void
    {
        for ($i = 0; ; $i++) {
            try {
                $this->session->commitTransaction();
                return;
            } catch (Throwable $e) {
                if ($i < 3 && self::hasLabel($e, 'UnknownTransactionCommitResult')) {
                    continue;
                }
                throw $e instanceof DbException ? $e : DbException::from($e);
            }
        }
    }

    // ============================================================== helpers

    private function ns(string $coll): string
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]{0,63}$/', $coll)) {
            throw new \InvalidArgumentException("Invalid collection name: $coll");
        }
        return $this->db . '.' . $coll;
    }

    private function opts(): array
    {
        return $this->session ? ['session' => $this->session] : [];
    }

    private function update(string $coll, array|object $filter, array|object $update, array $options): array
    {
        $bulk = new BulkWrite();
        $bulk->update($filter, $update, $options);
        $r = $this->write($coll, $bulk);
        $up = $r->getUpsertedIds();
        return ['matched' => (int)$r->getMatchedCount(), 'modified' => (int)$r->getModifiedCount(), 'upsertedId' => $up ? reset($up) : null];
    }

    private function write(string $coll, BulkWrite $bulk): \MongoDB\Driver\WriteResult
    {
        return $this->guard(fn() => $this->manager->executeBulkWrite($this->ns($coll), $bulk, $this->opts()));
    }

    /** Converts driver exceptions into DbException (keeps the server code and labels). */
    private function guard(callable $op): mixed
    {
        try {
            return $op();
        } catch (BulkWriteException | CommandException | DriverRuntimeException $e) {
            throw DbException::from($e);
        }
    }

    private static function hasLabel(Throwable $e, string $label): bool
    {
        for ($x = $e; $x !== null; $x = $x->getPrevious()) {
            if (method_exists($x, 'hasErrorLabel') && $x->hasErrorLabel($label)) {
                return true;
            }
        }
        return false;
    }

    // ===================================================== BSON value helpers

    /** Parse a client-supplied id. Invalid strings give null (→ treat as "not found"). */
    public static function id(mixed $value): ?ObjectId
    {
        if ($value instanceof ObjectId) {
            return $value;
        }
        if (is_string($value) && preg_match('/^[a-f0-9]{24}$/i', $value)) {
            return new ObjectId(strtolower($value));
        }
        return null;
    }

    public static function now(): UTCDateTime
    {
        return new UTCDateTime();
    }

    /** UTCDateTime from 'Y-m-d', 'Y-m-d H:i:s', a timestamp or a DateTime (in the app timezone). */
    public static function date(string|int|DateTimeInterface $value): UTCDateTime
    {
        if (is_int($value)) {
            return new UTCDateTime($value * 1000);
        }
        if (is_string($value)) {
            $value = new DateTimeImmutable($value, new DateTimeZone(date_default_timezone_get()));
        }
        return new UTCDateTime($value);
    }

    /** Calendar date (no time) stored as UTC midnight — used for dates like hireDate. */
    public static function day(string $ymd): UTCDateTime
    {
        return new UTCDateTime(new DateTimeImmutable($ymd . ' 00:00:00', new DateTimeZone('UTC')));
    }

    /** Integer cents → Decimal128 money (exact). */
    public static function money(int $cents): Decimal128
    {
        $sign = $cents < 0 ? '-' : '';
        $abs = abs($cents);
        return new Decimal128(sprintf('%s%d.%02d', $sign, intdiv($abs, 100), $abs % 100));
    }

    /** Money (Decimal128, numeric string, int, float) → integer cents. */
    public static function cents(mixed $value): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        $s = (string)$value;
        if (preg_match('/^(-?)(\d+)(?:\.(\d+))?$/', $s, $m)) {
            $frac = str_pad(substr(($m[3] ?? '') . '00', 0, 3), 3, '0');
            $c = (int)$m[2] * 100 + intdiv((int)$frac + 5, 10);     // round half up on the 3rd decimal
            return $m[1] === '-' ? -$c : $c;
        }
        return (int)round((float)$s * 100);
    }

    /** Case-insensitive "contains" regex for user search text (metacharacters escaped). */
    public static function contains(string $text): Regex
    {
        return new Regex(preg_quote($text, '/'), 'i');
    }

    /**
     * Convert BSON values for views/JSON: ObjectId → hex string, UTCDateTime →
     * 'Y-m-d H:i:s' (app timezone), Decimal128 → string; "_id" keys become "id".
     */
    public static function plain(mixed $v): mixed
    {
        if ($v instanceof ObjectId || $v instanceof Decimal128) {
            return (string)$v;
        }
        if ($v instanceof UTCDateTime) {
            return $v->toDateTime()->setTimezone(new DateTimeZone(date_default_timezone_get()))->format('Y-m-d H:i:s');
        }
        if (is_array($v)) {
            $out = [];
            foreach ($v as $k => $x) {
                $out[$k === '_id' ? 'id' : $k] = self::plain($x);
            }
            return $out;
        }
        return $v;
    }
}
