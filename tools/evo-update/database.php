<?php

declare(strict_types=1);

namespace EvoUpdate;

use PDO;

function run(array $args, ?string $cwd = null, $input = null, $output = null): void
{
    $fds = [$input ?? ['file', '/dev/null', 'r'], $output ?? STDOUT, STDERR];
    if (isset($GLOBALS['updateLock'])) {
        $fds[3] = $GLOBALS['updateLock'];
    }
    $process = proc_open($args, $fds, $pipes, $cwd);
    if (!is_resource($process) || proc_close($process) !== 0) {
        fail('Command failed: ' . basename($args[0]));
    }
}

function identity(PDO $pdo): array
{
    return $pdo->query('SELECT @@server_uuid, DATABASE(), CURRENT_USER()')->fetch(PDO::FETCH_NUM);
}

function connection(array $cfg): PDO
{
    $socket = $cfg['unix_socket'] ?? '';
    $address = $socket !== '' ? "unix_socket=$socket" : 'host=' . $cfg['host'] . ';port=' . ($cfg['port'] ?: 3306);
    return new PDO("mysql:$address;dbname=" . $cfg['database'], $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function client(array $cfg, string $private, bool $dump, $stream): void
{
    $options = ['user' => $cfg['username'], 'password' => $cfg['password'], 'host' => $cfg['host'],
        'port' => $cfg['port'] ?: 3306, 'socket' => $cfg['unix_socket'] ?? ''];
    $file = tempnam($private, 'mysql-');
    try {
        $contents = "[client]\n";
        foreach ($options as $key => $value) {
            if ($value !== '') {
                $contents .= $key . '="' . strtr((string)$value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . "\"\n";
            }
        }
        file_put_contents($file, $contents);
        $args = [$dump ? 'mysqldump' : 'mysql', '--defaults-file=' . $file];
        if ($dump) {
            array_push($args, '--single-transaction', '--quick', '--no-tablespaces', '--skip-lock-tables',
                '--skip-add-locks', '--skip-add-drop-table', '--skip-triggers', '--set-gtid-purged=OFF', '--hex-blob');
        }
        $args[] = $cfg['database'];
        run($args, null, $dump ? null : $stream, $dump ? $stream : null);
    } finally {
        unlink($file);
    }
}

function schemaObjects(PDO $pdo, string $prefix): array
{
    $tables = $pdo->query('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($tables as $table => $engine) {
        if ($engine !== 'InnoDB' || !str_starts_with($table, $prefix)) {
            fail("Requires a dedicated database with InnoDB tables: $table");
        }
    }
    foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA'] as $table => $column) {
        if ($pdo->query("SELECT COUNT(*) FROM information_schema.$table WHERE $column=DATABASE()")->fetchColumn() > 0) {
            fail("Custom $table require a site-specific database copy");
        }
    }
    return $tables;
}

function databaseWorker(string $action, array $op, string $work): void
{
    $root = $op['stage'] ?? '';
    if ($action === 'clone' || $action === 'preflight') {
        // Read only the standard installer connection file. Do not boot Evo against the live DB.
        if (!function_exists('env')) {
            require __DIR__ . '/installer-env.php';
        }
        $configRoot = $action === 'preflight' ? $op['old'] : $root;
        $cfg = require "$configRoot/core/config/database/connections/default.php";
        $prefix = $cfg['prefix'];
        if ($cfg['driver'] !== 'mysql' || !preg_match('/^[a-zA-Z0-9_]+$/D', $prefix)) {
            fail('Requires MySQL with a nonempty standard table prefix');
        }
        $dest = array_replace($cfg, $op['database']);
        $pdo = connection($cfg);
        $next = connection($dest);
        $here = identity($pdo);
        $to = identity($next);
        if ($here[0] !== $to[0] || $here[1] === $to[1] || $here[2] === $to[2]) {
            fail('Create a separate empty database and a separate account on the same MySQL server');
        }
        $defaults = 'SELECT @@character_set_database, @@collation_database';
        if ($pdo->query($defaults)->fetch(PDO::FETCH_NUM) !== $next->query($defaults)->fetch(PDO::FETCH_NUM)) {
            fail('Candidate database character set and collation must match the source');
        }
        $oldTables = schemaObjects($pdo, $prefix);
        if (!$oldTables || schemaObjects($next, $prefix)) {
            fail('Expected an installed source and an empty destination database');
        }
        $history = $pdo->query("SELECT migration FROM `{$prefix}migrations_install`")->fetchAll(PDO::FETCH_COLUMN);
        $sourceNames = migrations($op['source']);
        $targetNames = migrations($op['target']);
        if (array_diff(array_intersect($history, $targetNames), $sourceNames)) {
            fail('The database already contains target migrations absent from the source release');
        }
        if (array_diff($sourceNames, $history) || count(array_unique($history)) !== count($history)) {
            fail('Incomplete source migration history');
        }
        $dropClosure = '2026_12_09_000000_drop_site_content_closure_table';
        if (in_array('2020_09_12_110820_create_site_content_closure', $sourceNames, true)
            && !isset($oldTables[$prefix . 'site_content_closure']) && !in_array($dropClosure, $history, true)) {
            fail('Source database is missing the closure table recorded by its migration history');
        }
        if (in_array('2026_01_06_215911_change_tmplvars_content_indexes', $history, true)) {
            verifyTvIndex($pdo, $prefix);
        }
        if ($action === 'preflight') {
            echo 'Pending core migrations: ' . implode(', ', array_diff(migrations($op['target']), $history)) . PHP_EOL;
            return;
        }
        $dump = fopen("$work/database.sql", 'xb');
        try {
            client($cfg, $work, true, $dump);
        } finally {
            fclose($dump);
        }
        $input = fopen("$work/database.sql", 'rb');
        try {
            client($dest, $work, false, $input);
        } finally {
            fclose($input);
        }
        if (schemaObjects($next, $prefix) !== $oldTables) {
            fail('Database copy has a different table inventory');
        }
        foreach (array_keys($oldTables) as $table) {
            $sql = 'SELECT COUNT(*) FROM `' . str_replace('`', '``', $table) . '`';
            if ((int)$pdo->query($sql)->fetchColumn() !== (int)$next->query($sql)->fetchColumn()) {
                fail("Row count differs after database copy: $table");
            }
        }
        $file = "$root/core/config/database/connections/default.php";
        $mode = fileperms($file) & 0777;
        $temp = tempnam(dirname($file), 'connection-');
        file_put_contents($temp, "<?php\nreturn " . var_export($dest, true) . ";\n");
        chmod($temp, $mode);
        rename($temp, $file);
        return;
    }

    chdir($root);
    define('IN_INSTALL_MODE', true);
    define('IN_MANAGER_MODE', true);
    define('MODX_API_MODE', true);
    require $root . '/index.php';
    $app = evolutionCMS();
    $db = $app['db']->connection();
    $pdo = $db->getPdo();
    $prefix = $db->getTablePrefix();
    $journal = $db->table('migrations_install');
    $here = identity($pdo);
    $to = identity(connection(array_replace($db->getConfig(), $op['database'])));
    if ($here !== $to) {
        fail('Candidate site is not using the designated new database and account');
    }
    $sourceMigrations = migrations($op['source']);
    $targetMigrations = migrations($op['target']);
    $history = $journal->pluck('migration')->all();
    if (array_diff($sourceMigrations, $history) || count($history) !== count(array_unique($history))) {
        fail('Incomplete or duplicate source migration history');
    }
    $indexMigration = '2026_01_06_215911_change_tmplvars_content_indexes';
    $closureMigration = '2026_12_09_000000_drop_site_content_closure_table';
    if (in_array($indexMigration, $history, true)) {
        verifyTvIndex($pdo, $prefix);
    }
    if ($action === 'migrate') {
        $console = $app['Console'];
        $path = $op['target'] . '/install/stubs';
        if ($console->call('migrate', ['--path' => "$path/migrations", '--realpath' => true, '--force' => true]) !== 0) {
            fail('Core migration failed');
        }
        foreach (glob("$path/seeds/update/*.php") as $file) {
            require_once $file;
            $class = 'EvolutionCMS\\Installer\\Update\\' . basename($file, '.php');
            if (!is_subclass_of($class, \Illuminate\Database\Seeder::class) ||
                $console->call('db:seed', ['--class' => $class, '--force' => true]) !== 0) {
                fail("Update seeder failed: $class");
            }
        }
    }
    if (array_diff($targetMigrations, $journal->pluck('migration')->all())) {
        fail('Missing target migration in migrations_install');
    }
    if (in_array($indexMigration, $targetMigrations, true)) {
        verifyTvIndex($pdo, $prefix);
    }
    if (in_array($closureMigration, $targetMigrations, true) && $db->getSchemaBuilder()->hasTable('site_content_closure')) {
        fail('The migrated database still contains the closure table');
    }
}

function verifyTvIndex(PDO $pdo, string $prefix): void
{
    $query = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME=? AND INDEX_NAME='uq_tmplvarid_contentid' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
    $query->execute([$prefix . 'site_tmplvar_contentvalues']);
    if ($query->fetchAll(PDO::FETCH_COLUMN) !== ['tmplvarid', 'contentid']) {
        fail('Missing or incorrect unique TV index uq_tmplvarid_contentid');
    }
}
