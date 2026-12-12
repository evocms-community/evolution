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
        fail('Команда завершилась с ошибкой: ' . basename($args[0]));
    }
}

function connection(array $cfg): PDO
{
    $socket = $cfg['unix_socket'] ?? '';
    $address = $socket !== '' ? "unix_socket=$socket" : 'host=' . $cfg['host'] . ';port=' . ($cfg['port'] ?: 3306);
    return new PDO("mysql:$address;dbname=" . $cfg['database'], $cfg['username'], $cfg['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
}

function identity(PDO $pdo): array
{
    return $pdo->query('SELECT @@server_uuid, DATABASE(), CURRENT_USER()')->fetch(PDO::FETCH_NUM);
}

function tableName(string $name): string
{
    return '`' . str_replace('`', '``', $name) . '`';
}

function inventory(PDO $pdo, string $prefix): array
{
    $tables = $pdo->query('SELECT TABLE_NAME, ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() ORDER BY TABLE_NAME')->fetchAll(PDO::FETCH_KEY_PAIR);
    $manifest = [];
    foreach ($tables as $table => $engine) {
        if ($engine !== 'InnoDB' || !str_starts_with($table, $prefix)) {
            fail("Для резервирования нужна выделенная БД с таблицами InnoDB: $table");
        }
        $create = $pdo->query('SHOW CREATE TABLE ' . tableName($table))->fetch(PDO::FETCH_NUM)[1];
        $manifest[$table] = [
            'schema' => hash('sha256', $create),
            'rows' => (int) $pdo->query('SELECT COUNT(*) FROM ' . tableName($table))->fetchColumn(),
        ];
    }
    foreach (['TRIGGERS' => 'TRIGGER_SCHEMA', 'EVENTS' => 'EVENT_SCHEMA', 'ROUTINES' => 'ROUTINE_SCHEMA'] as $object => $column) {
        if ($pdo->query("SELECT COUNT(*) FROM information_schema.$object WHERE $column=DATABASE()")->fetchColumn() > 0) {
            fail("Пользовательские $object требуют отдельной процедуры резервирования");
        }
    }
    return $manifest;
}

function readConnection(array $op): array
{
    // Чтение .env выполняется штатной библиотекой в отдельном процессе без запуска Evo.
    require $op['site'] . '/core/vendor/autoload.php';
    $custom = $op['site'] . '/core/custom';
    if (is_readable("$custom/.env")) {
        \Dotenv\Dotenv::createImmutable($custom)->load();
    }
    $file = "$custom/config/database/connections/default.php";
    if (!is_file($file)) {
        $file = $op['site'] . '/core/config/database/connections/default.php';
    }
    $cfg = require $file;
    if ($cfg['driver'] !== 'mysql' || !preg_match('/^[a-zA-Z0-9_]+$/D', $cfg['prefix'] ?? '')) {
        fail('Поддерживается MySQL с непустым штатным префиксом таблиц');
    }
    return $cfg;
}

function sourceHistory(PDO $pdo, array $op, string $prefix): array
{
    $history = $pdo->query('SELECT migration FROM ' . tableName($prefix . 'migrations_install') . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    if (array_diff(migrations($op['source']), $history) || count($history) !== count(array_unique($history))) {
        fail('Журнал исходных миграций неполон или содержит дубликаты');
    }
    return $history;
}

function clientProcess(array $cfg, string $work, bool $dump): array
{
    $options = ['user' => $cfg['username'], 'password' => $cfg['password'], 'host' => $cfg['host'],
        'port' => $cfg['port'] ?: 3306, 'socket' => $cfg['unix_socket'] ?? ''];
    $file = tempnam($work, '.mysql-');
    $contents = "[client]\n";
    foreach ($options as $key => $value) {
        if ($value !== '') {
            $contents .= $key . '="' . strtr((string) $value, ["\\" => "\\\\", '"' => '\\"', "\n" => '\\n', "\r" => '\\r', "\t" => '\\t']) . "\"\n";
        }
    }
    file_put_contents($file, $contents);
    $args = [$dump ? 'mysqldump' : 'mysql', '--defaults-file=' . $file];
    if ($dump) {
        array_push($args, '--single-transaction', '--quick', '--no-tablespaces', '--skip-lock-tables',
            '--skip-add-locks', '--set-gtid-purged=OFF', '--hex-blob');
    }
    $args[] = $cfg['database'];
    $fds = [
        $dump ? ['file', '/dev/null', 'r'] : ['pipe', 'r'],
        $dump ? ['pipe', 'w'] : ['file', "$work/mysql-restore.log", 'a'],
        ['file', "$work/mysql-errors.log", 'a'],
        3 => $GLOBALS['updateLock'],
    ];
    $process = proc_open($args, $fds, $pipes);
    if (!is_resource($process)) {
        unlink($file);
        fail('Не удалось запустить клиент MySQL');
    }
    return [$process, $pipes[$dump ? 1 : 0], $file];
}

function dumpDatabase(array $op, string $work): void
{
    $cfg = jsonFile("$work/connection.json");
    $pdo = connection($cfg);
    $before = ['identity' => identity($pdo), 'tables' => inventory($pdo, $cfg['prefix']),
        'history' => sourceHistory($pdo, $op, $cfg['prefix'])];
    $gzip = gzopen("$work/database.sql.gz.partial", 'wb6');
    [$process, $pipe, $credentials] = clientProcess($cfg, $work, true);
    try {
        while (!feof($pipe)) {
            $chunk = fread($pipe, 65536);
            if ($chunk === false || gzwrite($gzip, $chunk) !== strlen($chunk)) {
                fail('Не удалось записать сжатый дамп');
            }
        }
    } finally {
        fclose($pipe);
        gzclose($gzip);
        $status = proc_close($process);
        unlink($credentials);
    }
    if ($status !== 0) {
        fail("mysqldump завершился с ошибкой, см. $work/mysql-errors.log");
    }
    if ($before['tables'] !== inventory($pdo, $cfg['prefix'])) {
        fail('База изменилась во время дампа. Проверьте остановку всех источников записи');
    }
    rename("$work/database.sql.gz.partial", "$work/database.sql.gz");
    $before['sha256'] = hash_file('sha256', "$work/database.sql.gz");
    persist("$work/database.json", $before);
}

function restoreDatabase(string $work): void
{
    $cfg = jsonFile("$work/connection.json");
    $before = jsonFile("$work/database.json");
    if (!hash_equals($before['sha256'], hash_file('sha256', "$work/database.sql.gz"))) {
        fail('Резервный дамп повреждён. Восстановление БД не начиналось');
    }
    $pdo = connection($cfg);
    if (identity($pdo) !== $before['identity']) {
        fail('Изменилась целевая БД или учётная запись');
    }
    // Повтор восстановления начинает с чистой схемы, включая объекты незавершённой миграции.
    $pdo->exec('SET FOREIGN_KEY_CHECKS=0');
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$name, $type]) {
        $pdo->exec(($type === 'VIEW' ? 'DROP VIEW ' : 'DROP TABLE ') . tableName($name));
    }
    $pdo->exec('SET FOREIGN_KEY_CHECKS=1');
    $gzip = gzopen("$work/database.sql.gz", 'rb');
    [$process, $pipe, $credentials] = clientProcess($cfg, $work, false);
    try {
        while (!gzeof($gzip)) {
            $chunk = gzread($gzip, 65536);
            if ($chunk === false) {
                fail('Не удалось распаковать дамп');
            }
            $offset = 0;
            while ($offset < strlen($chunk)) {
                $written = fwrite($pipe, substr($chunk, $offset));
                if (!$written) {
                    fail('Клиент MySQL прекратил чтение дампа');
                }
                $offset += $written;
            }
        }
    } finally {
        gzclose($gzip);
        fclose($pipe);
        $status = proc_close($process);
        unlink($credentials);
    }
    if ($status !== 0 || inventory($pdo, $cfg['prefix']) !== $before['tables']) {
        fail("БД восстановлена не полностью. Запись закрыта, см. $work/mysql-errors.log");
    }
    $history = $pdo->query('SELECT migration FROM ' . tableName($cfg['prefix'] . 'migrations_install') . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
    if ($history !== $before['history']) {
        fail('Журнал после восстановления отличается от исходного');
    }
}

function databaseWorker(string $action, array $op, string $work): void
{
    if ($action === 'inspect') {
        $cfg = readConnection($op);
        $pdo = connection($cfg);
        inventory($pdo, $cfg['prefix']);
        $history = sourceHistory($pdo, $op, $cfg['prefix']);
        persist("$work/connection.json", $cfg);
        echo 'Ожидающие миграции: ' . implode(', ', array_diff(migrations($op['target']), $history)) . PHP_EOL;
        return;
    }
    if ($action === 'dump') {
        dumpDatabase($op, $work);
        return;
    }
    if ($action === 'restore') {
        restoreDatabase($work);
        return;
    }

    $cfg = jsonFile("$work/connection.json");
    chdir($op['site']);
    define('IN_INSTALL_MODE', true);
    define('IN_MANAGER_MODE', true);
    define('MODX_API_MODE', true);
    require $op['site'] . '/index.php';
    $app = evolutionCMS();
    $db = $app['db']->connection();
    if (identity($db->getPdo()) !== identity(connection($cfg))) {
        fail('Ядро подключилось к другой базе');
    }
    $console = $app['Console'];
    if ($action === 'migrate') {
        $path = $op['target'] . '/install/stubs';
        if ($console->call('migrate', ['--path' => "$path/migrations", '--realpath' => true, '--force' => true]) !== 0) {
            fail('Не завершились миграции ядра');
        }
        echo $console->output();
        foreach (glob("$path/seeds/update/*.php") as $file) {
            require_once $file;
            $class = 'EvolutionCMS\\Installer\\Update\\' . basename($file, '.php');
            if (!is_subclass_of($class, \Illuminate\Database\Seeder::class)
                || $console->call('db:seed', ['--class' => $class, '--force' => true]) !== 0) {
                fail("Не завершился update-сидер: $class");
            }
            echo $console->output();
        }
    }
    $history = $db->table('migrations_install')->pluck('migration')->all();
    $names = migrations($op['target']);
    if (array_diff($names, $history) || count($history) !== count(array_unique($history))) {
        fail('После обновления не подтверждён журнал миграций');
    }
    if (in_array('2026_12_09_000000_drop_site_content_closure_table', $names, true)
        && $db->getSchemaBuilder()->hasTable('site_content_closure')) {
        fail('Таблица site_content_closure не удалена');
    }
    verifyTvIndex($db->getPdo(), $cfg['prefix']);
}

function verifyTvIndex(PDO $pdo, string $prefix): void
{
    $query = $pdo->prepare("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA=DATABASE()
        AND TABLE_NAME=? AND INDEX_NAME='uq_tmplvarid_contentid' AND NON_UNIQUE=0 ORDER BY SEQ_IN_INDEX");
    $query->execute([$prefix . 'site_tmplvar_contentvalues']);
    if ($query->fetchAll(PDO::FETCH_COLUMN) !== ['tmplvarid', 'contentid']) {
        fail('Отсутствует составной уникальный индекс TV uq_tmplvarid_contentid');
    }
}
