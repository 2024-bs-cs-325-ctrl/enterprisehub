<?php
declare(strict_types=1);

/**
 * Generates docs/data-dictionary.md from INFORMATION_SCHEMA, so the
 * dictionary always matches the live schema.
 *
 *   php database/tools/data_dictionary.php [host] [port] [user] [password]
 */

if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

[$host, $port, $user, $pass] = [$argv[1] ?? '127.0.0.1', $argv[2] ?? '3306', $argv[3] ?? 'root', $argv[4] ?? ''];
$pdo = new PDO("mysql:host=$host;port=$port;dbname=information_schema;charset=utf8mb4", $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);
$db = 'enterprisehub';

$tables = $pdo->query("SELECT table_name, table_comment FROM tables
                       WHERE table_schema='$db' AND table_type='BASE TABLE' ORDER BY table_name")->fetchAll();

$colsSt = $pdo->prepare("SELECT column_name, column_type, is_nullable, column_default, column_key, extra, column_comment
                         FROM columns WHERE table_schema='$db' AND table_name=? ORDER BY ordinal_position");
$fkSt = $pdo->prepare("SELECT k.constraint_name, GROUP_CONCAT(k.column_name ORDER BY k.ordinal_position) cols,
                              k.referenced_table_name ref_table,
                              GROUP_CONCAT(k.referenced_column_name ORDER BY k.ordinal_position) ref_cols,
                              r.delete_rule
                       FROM key_column_usage k
                       JOIN referential_constraints r
                         ON r.constraint_schema = k.constraint_schema AND r.constraint_name = k.constraint_name
                        AND r.table_name = k.table_name
                       WHERE k.table_schema='$db' AND k.table_name=? AND k.referenced_table_name IS NOT NULL
                       GROUP BY k.constraint_name, k.referenced_table_name, r.delete_rule ORDER BY k.constraint_name");
$ckSt = $pdo->prepare("SELECT constraint_name, check_clause FROM check_constraints
                       WHERE constraint_schema='$db' AND table_name=? ORDER BY constraint_name");
$ixSt = $pdo->prepare("SELECT index_name, non_unique, GROUP_CONCAT(column_name ORDER BY seq_in_index) cols, index_type
                       FROM statistics WHERE table_schema='$db' AND table_name=?
                       GROUP BY index_name, non_unique, index_type ORDER BY index_name='PRIMARY' DESC, non_unique, index_name");

$esc = fn($v) => str_replace(['|', "\n"], ['\\|', ' '], (string)$v);

$md  = "# EnterpriseHub — Data Dictionary\n\n";
$md .= "> Generated from `INFORMATION_SCHEMA` by `database/tools/data_dictionary.php` on " . date('Y-m-d H:i') . ".\n";
$md .= "> " . count($tables) . " tables.\n\n## Tables\n\n";
foreach ($tables as $t) {
    $md .= "- [`{$t['table_name']}`](#{$t['table_name']}) — " . $esc($t['table_comment']) . "\n";
}

foreach ($tables as $t) {
    $name = $t['table_name'];
    $md .= "\n---\n\n### $name\n\n";
    if ($t['table_comment'] !== '') {
        $md .= $esc($t['table_comment']) . "\n\n";
    }
    $md .= "| Column | Type | Null | Default | Key | Extra | Comment |\n|---|---|---|---|---|---|---|\n";
    $colsSt->execute([$name]);
    foreach ($colsSt->fetchAll() as $c) {
        $md .= sprintf("| `%s` | %s | %s | %s | %s | %s | %s |\n",
            $c['column_name'], $esc($c['column_type']), $c['is_nullable'], $esc($c['column_default'] ?? ''),
            $c['column_key'], $esc($c['extra']), $esc($c['column_comment']));
    }

    $ixSt->execute([$name]);
    $md .= "\n**Indexes**\n\n";
    foreach ($ixSt->fetchAll() as $i) {
        $kind = $i['index_name'] === 'PRIMARY' ? 'PRIMARY KEY' : ($i['index_type'] === 'FULLTEXT' ? 'FULLTEXT' : ($i['non_unique'] ? 'INDEX' : 'UNIQUE'));
        $md .= "- $kind `{$i['index_name']}` ({$i['cols']})\n";
    }

    $fkSt->execute([$name]);
    $fks = $fkSt->fetchAll();
    if ($fks) {
        $md .= "\n**Foreign keys**\n\n";
        foreach ($fks as $f) {
            $md .= "- `{$f['constraint_name']}`: ({$f['cols']}) → `{$f['ref_table']}`({$f['ref_cols']}) ON DELETE {$f['delete_rule']}\n";
        }
    }

    $ckSt->execute([$name]);
    $cks = $ckSt->fetchAll();
    if ($cks) {
        $md .= "\n**Check constraints**\n\n";
        foreach ($cks as $c) {
            $md .= "- `{$c['constraint_name']}`: `" . $esc($c['check_clause']) . "`\n";
        }
    }
}

$out = dirname(__DIR__, 2) . '/docs/data-dictionary.md';
file_put_contents($out, $md);
echo "Wrote $out (" . count($tables) . " tables)\n";
