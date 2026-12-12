<?php

declare(strict_types=1);

namespace EvoUpdate;

use Throwable;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require __DIR__ . '/files.php';
require __DIR__ . '/database.php';

function buildPhar(string $file): void
{
    if (file_exists($file) || !str_ends_with($file, '.phar')) {
        fail('Укажите новое имя файла с расширением .phar');
    }
    $archive = new \Phar($file);
    $archive->startBuffering();
    foreach (['update.php', 'database.php', 'files.php'] as $script) {
        $archive->addFile(__DIR__ . '/' . $script, $script);
    }
    $archive->setStub("<?php Phar::mapPhar('evo-update.phar'); require 'phar://evo-update.phar/update.php'; __HALT_COMPILER();");
    $archive->setSignatureAlgorithm(\Phar::SHA256);
    $archive->stopBuffering();
}

function worker(array $op, string $work, string $action): void
{
    $ticket = bin2hex(random_bytes(16));
    persist("$work/plan.json", $op);
    run([PHP_BINARY, \Phar::running(false) ?: __FILE__, 'worker', $work, $action, $ticket]);
    // Обработчик ошибок Evo иногда возвращает 0 после фатальной ошибки.
    if (!is_file("$work/$ticket") || file_get_contents("$work/$ticket") !== $action) {
        fail("Дочерний процесс не подтвердил завершение: $action");
    }
    unlink("$work/$ticket");
}

function hook(array $op, string $action): void
{
    echo "Обслуживание: $action\n";
    run([$op['hook'], $action, $op['site'], $op['site']]);
}

function readPlan(string $path): array
{
    if ((fileperms($path) & 0077) !== 0) {
        fail('Файл плана должен иметь права 600');
    }
    $op = jsonFile($path);
    foreach (['site', 'source', 'target', 'hook', 'composer', 'source_sha256', 'target_sha256'] as $key) {
        if (!is_string($op[$key] ?? null) || $op[$key] === '') {
            fail("Не задано поле плана: $key");
        }
    }
    foreach (['site', 'source', 'target', 'hook', 'composer'] as $key) {
        if (!str_starts_with($op[$key], '/') || !realpath($op[$key])) {
            fail("Нужен существующий абсолютный путь: $key");
        }
        $op[$key] = realpath($op[$key]);
    }
    if (!is_file($op['hook']) || !is_executable($op['hook']) || !is_file($op['composer'])) {
        fail('Нужны исполняемый скрипт обслуживания и файл Composer CLI/PHAR');
    }
    $directories = [$op['site'], $op['source'], $op['target']];
    foreach ($directories as $i => $dir) {
        if (!is_dir($dir)) {
            fail("Не найден каталог: $dir");
        }
        foreach (array_merge(array_slice($directories, $i + 1), [$op['hook'], $op['composer'], realpath($path)]) as $other) {
            if (str_starts_with("$other/", "$dir/") || str_starts_with("$dir/", "$other/")) {
                fail('Сайт, дистрибутивы и служебные файлы должны находиться отдельно');
            }
        }
    }
    $base = stateDir($op['site']);
    foreach (array_merge($directories, [$op['hook'], $op['composer'], realpath($path)]) as $input) {
        if (str_starts_with("$input/", "$base/")) {
            fail('Входные файлы не должны находиться в каталоге операции');
        }
    }
    return $op;
}

function composer(array $op, array $arguments, string $root): void
{
    run(array_merge([PHP_BINARY, $op['composer'], '--no-interaction'], $arguments), "$root/core");
}

function checkFiles(array $op): void
{
    verifyRelease($op['source'], $op['source_sha256']);
    verifyRelease($op['target'], $op['target_sha256']);
    if ($op['source_sha256'] === $op['target_sha256']) {
        fail('Исходная и целевая сборки совпадают');
    }
    // У r4 версия 3.2.0-r4, а ветка 3.2.0 пока сообщает 3.1.32.
    // Маршрут задаётся отпечатками сборок и проверяется по журналу миграций.
    fileChanges($op);
    verifyVendor($op['site']);
    composer($op, ['--no-plugins', '--no-scripts', 'check-platform-reqs', '--lock', '--no-dev'], $op['target']);
}

function stateDir(string $site): string
{
    return dirname($site) . '/.evo-update-' . basename($site);
}

function setPhase(string $base, array &$state, string $phase): void
{
    $state['phase'] = $phase;
    persist("$base/state.json", $state);
    echo "Этап: $phase\n";
}

function verifyFiles(array $op): void
{
    verifyRelease($op['target'], $op['target_sha256']);
    foreach (releaseFiles($op['target']) as $path => $hash) {
        if ($path !== 'core/composer.lock' && (!is_file($op['site'] . "/$path")
            || hash_file('sha256', $op['site'] . "/$path") !== $hash)) {
            fail("Не подтверждён файл нового ядра: $path");
        }
    }
    verifyVendor($op['site']);
}

function restore(array $op, string $base, string $work, array &$state): void
{
    if (in_array($state['phase'], ['opening', 'done'], true)) {
        fail('После начала открытия трафика автоматический откат запрещён');
    }
    if ($state['phase'] !== 'reopening-old') {
        setPhase($base, $state, 'restoring');
        hook($op, 'close');
        if ($state['database_dirty']) {
            worker($op, $work, 'restore');
        }
        if (is_file("$work/files.json")) {
            writeRelease($op, $work, true);
        }
        if (is_dir("$work/vendor")) {
            removeTree($op['site'] . '/core/vendor');
            rename("$work/vendor", $op['site'] . '/core/vendor');
        }
        clearCaches($op['site']);
        verifyVendor($op['site']);
        hook($op, 'check-old');
        // Повтор open не должен повторно заливать БД, уже открытую для записи.
        setPhase($base, $state, 'reopening-old');
    }
    hook($op, 'open');
    setPhase($base, $state, 'restored');
}

function apply(array $op, string $base, string $work, array &$state): void
{
    setPhase($base, $state, 'closing');
    hook($op, 'close');
    worker($op, $work, 'inspect');
    setPhase($base, $state, 'dumping');
    worker($op, $work, 'dump');
    setPhase($base, $state, 'backing-files');
    backupFiles($op, $work);
    setPhase($base, $state, 'saving-vendor');
    rename($op['site'] . '/core/vendor', "$work/vendor");
    setPhase($base, $state, 'composer');
    foreach (['composer.json', 'composer.lock'] as $name) {
        $to = $op['site'] . "/core/$name";
        copyFile($op['target'] . "/core/$name", $to, 0644, operationTemp($to, $work));
    }
    composer($op, ['update', '--no-dev', '--no-scripts', '--prefer-dist'], $op['site']);
    composer($op, ['--no-plugins', '--no-scripts', 'check-platform-reqs', '--no-dev'], $op['site']);
    verifyVendor($op['site']);
    setPhase($base, $state, 'writing-files');
    verifyRelease($op['target'], $op['target_sha256']);
    writeRelease($op, $work, false);
    clearCaches($op['site']);
    // Флаг записывается до первого SQL целевого ядра.
    $state['database_dirty'] = true;
    setPhase($base, $state, 'migrating');
    worker($op, $work, 'migrate');
    setPhase($base, $state, 'checking');
    verifyFiles($op);
    worker($op, $work, 'verify');
    hook($op, 'check-new');
    setPhase($base, $state, 'opening');
    hook($op, 'open');
    setPhase($base, $state, 'done');
}

function update(string $verb, string $arg): void
{
    $withPlan = in_array($verb, ['plan', 'apply'], true);
    $op = $withPlan ? readPlan($arg) : [];
    $site = $withPlan ? $op['site'] : realpath($arg);
    if (!$site || !is_dir($site)) {
        fail('Не найден каталог сайта');
    }
    $base = stateDir($site);
    if ($verb === 'plan') {
        checkFiles($op);
        $probe = sys_get_temp_dir() . '/evo-plan-' . bin2hex(random_bytes(8));
        mkdir($probe, 0700);
        $GLOBALS['updateLock'] = tmpfile();
        try {
            worker($op, $probe, 'inspect');
        } finally {
            removeTree($probe);
        }
        return;
    }
    if (!is_dir($base)) {
        if ($verb !== 'apply') {
            fail('Для этого сайта нет сохранённой операции');
        }
        mkdir($base, 0700);
    }
    if (is_link($base) || (fileperms($base) & 0077) || stat($base)['dev'] !== stat("$site/core")['dev']) {
        fail('Нужен закрытый каталог операции на файловой системе сайта');
    }
    $lock = fopen("$base/lock", 'c');
    if (!flock($lock, ($verb === 'status' ? LOCK_SH : LOCK_EX) | LOCK_NB)) {
        fail('Для этого сайта уже выполняется операция');
    }
    $GLOBALS['updateLock'] = $lock;
    $state = is_file("$base/state.json") ? jsonFile("$base/state.json") : [];
    if ($verb === 'status') {
        echo json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        return;
    }
    if ($verb === 'apply') {
        if ($state && !in_array($state['phase'], ['done', 'restored'], true)) {
            fail('Осталась незавершённая операция. Используйте resume или restore');
        }
        if ($state && $state['phase'] === 'done') {
            $previous = jsonFile("$base/" . $state['operation'] . '/plan.json');
            if ($previous['source_sha256'] === $op['source_sha256'] && $previous['target_sha256'] === $op['target_sha256']) {
                echo "Это обновление уже завершено\n";
                return;
            }
        }
        checkFiles($op);
        $id = bin2hex(random_bytes(8));
        $work = "$base/$id";
        mkdir($work, 0700);
        persist("$work/plan.json", $op);
        worker($op, $work, 'inspect');
        $state = ['operation' => $id, 'phase' => 'prepared', 'database_dirty' => false];
        setPhase($base, $state, 'prepared');
        try {
            apply($op, $base, $work, $state);
        } catch (Throwable $error) {
            $state['error'] = $error->getMessage();
            persist("$base/state.json", $state);
            if (!in_array($state['phase'], ['opening', 'done'], true)) {
                fwrite(STDERR, $error->getMessage() . "\nНачинается откат\n");
                restore($op, $base, $work, $state);
            }
            throw $error;
        }
        return;
    }
    if (!$state) {
        fail('Нет сохранённой операции');
    }
    $work = "$base/" . $state['operation'];
    $op = jsonFile("$work/plan.json");
    if (in_array($state['phase'], ['done', 'restored'], true)) {
        echo 'Операция уже завершена: ' . $state['phase'] . PHP_EOL;
    } elseif ($verb === 'resume' && $state['phase'] === 'opening') {
        hook($op, 'open');
        setPhase($base, $state, 'done');
    } else {
        restore($op, $base, $work, $state);
    }
}

set_error_handler(static function ($severity, $message, $file, $line) {
    if ((error_reporting() & $severity) && ($severity & (E_WARNING | E_USER_WARNING))) {
        throw new \ErrorException($message, 0, $severity, $file, $line);
    }
    return false;
});
try {
    $verb = $argv[1] ?? '';
    if ($verb === 'worker' && $argc === 5 && in_array($argv[3], ['inspect', 'dump', 'migrate', 'verify', 'restore'], true)
        && preg_match('/^[a-f0-9]{32}$/D', $argv[4])) {
        $GLOBALS['updateLock'] = fopen('php://fd/3', 'r');
        $op = jsonFile($argv[2] . '/plan.json');
        databaseWorker($argv[3], $op, $argv[2]);
        file_put_contents($argv[2] . '/' . $argv[4], $argv[3]);
    } elseif ($verb === 'build' && $argc === 3) {
        buildPhar($argv[2]);
    } elseif ($verb === 'fingerprint' && $argc === 3) {
        echo fingerprint(realpath($argv[2])) . PHP_EOL;
    } elseif ($argc === 3 && in_array($verb, ['plan', 'apply', 'status', 'resume', 'restore'], true)) {
        update($verb, $argv[2]);
    } else {
        fwrite(STDERR, "Usage: php update.php build OUTPUT.phar | fingerprint RELEASE | plan|apply PLAN.json | status|resume|restore SITE\n");
        exit(64);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
