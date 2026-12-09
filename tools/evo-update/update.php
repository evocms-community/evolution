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
        fail('Supply a new output path ending in .phar');
    }
    $archive = new \Phar($file);
    $archive->startBuffering();
    foreach (['update.php', 'database.php', 'files.php', 'installer-env.php'] as $script) {
        $archive->addFile(__DIR__ . '/' . $script, $script);
    }
    $archive->setStub("<?php Phar::mapPhar('evo-update.phar'); require 'phar://evo-update.phar/update.php'; __HALT_COMPILER();");
    $archive->setSignatureAlgorithm(\Phar::SHA256);
    $archive->stopBuffering();
}

function persist(string $file, array $data): void
{
    $temp = tempnam(dirname($file), 'state-');
    file_put_contents($temp, json_encode($data, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
    rename($temp, $file);
}

function worker(string $work, string $action): void
{
    $ticket = bin2hex(random_bytes(16));
    run([PHP_BINARY, \Phar::running(false) ?: __FILE__, 'worker', $work, $action, $ticket]);
    $receipt = "$work/$ticket";
    if (!is_file($receipt) || file_get_contents($receipt) !== $action) {
        fail("Evo worker did not confirm completion: $action");
    }
    unlink($receipt);
}

function hook(array $op, string $name): void
{
    echo "Host hook: $name\n";
    run([$op['hook'], $name, $op['site'], $op['stage']]);
}

function switchTo(string $link, string $from, string $to): void
{
    clearstatcache(true);
    if (is_link($link) && realpath($link) === $to) {
        return;
    }
    if (!is_link($link) || realpath($link) !== $from || !is_dir($to)) {
        fail("Unexpected active release; inspect $link");
    }
    $next = dirname($link) . '/.evo-link-' . bin2hex(random_bytes(8));
    symlink($to, $next);
    rename($next, $link);
    clearstatcache(true);
}

function readPlan(string $path): array
{
    if ((fileperms($path) & 0077) !== 0) {
        fail('The plan contains site credentials; use chmod 600');
    }
    $op = jsonFile($path);
    foreach (['site', 'source', 'target', 'source_sha256', 'target_sha256', 'hook', 'database'] as $key) {
        if (empty($op[$key])) {
            fail("Missing plan field: $key");
        }
    }
    foreach (['site', 'source', 'target', 'hook'] as $key) {
        if (!is_string($op[$key]) || !str_starts_with($op[$key], '/') || !realpath($op[$key])) {
            fail("Expected an existing absolute path: $key");
        }
    }
    $op['site'] = realpath(dirname($op['site'])) . '/' . basename($op['site']);
    if (!is_link($op['site']) || !is_executable($op['hook']) || !is_file($op['hook'])) {
        fail('Requires a document-root symlink and an executable maintenance hook');
    }
    foreach (['hook', 'source', 'target'] as $key) {
        $op[$key] = realpath($op[$key]);
    }
    $op['old'] = realpath($op['site']);
    $paths = [$op['old'], $op['source'], $op['target']];
    $external = [realpath($path), $op['hook'], dirname($op['site'])];
    foreach ($paths as $i => $dir) {
        foreach (array_merge(array_slice($paths, $i + 1), $external) as $other) {
            if (str_starts_with("$other/", "$dir/") || (in_array($other, $paths, true) && str_starts_with("$dir/", "$other/"))) {
                fail('Distributions, live files and private deployment inputs must be separate');
            }
        }
    }
    $private = stateDir($op['site']);
    foreach (array_merge($paths, [realpath($path), $op['hook']]) as $input) {
        if (str_starts_with("$input/", "$private/")) {
            fail('Deployment inputs must be outside the private operation directory');
        }
    }
    $database = $op['database'];
    if (!is_array($database) || array_diff(array_keys($database), ['database', 'username', 'password']) ||
        !isset($database['password']) || !preg_match('/^[a-zA-Z0-9_]+$/D', $database['database'] ?? '') ||
        empty($database['username'])) {
        fail('Supply database, username and password for a separate empty candidate database');
    }
    return $op;
}

function checkFiles(array $op): void
{
    verifyRelease($op['source'], $op['source_sha256'], false);
    verifyRelease($op['target'], $op['target_sha256'], true);
    if ($op['source_sha256'] === $op['target_sha256']) {
        fail('Source and target match');
    }
    $old = require $op['source'] . '/core/factory/version.php';
    $new = require $op['target'] . '/core/factory/version.php';
    if (version_compare($old['version'], $new['version'], '>')) {
        fail('Downgrades are unsupported');
    }
    $removed = array_diff(migrations($op['source']), migrations($op['target']));
    if (array_diff($removed, ['2020_09_12_110820_create_site_content_closure'])) {
        fail('Unknown migration baseline; this transition requires a reviewed route');
    }
    siteFiles($op['old'], $op['source'], $op['target'], null);
    run([PHP_BINARY, 'vendor/bin/composer', '--no-plugins', '--no-scripts', 'check-platform-reqs', '--no-dev'], $op['target'] . '/core');
    echo "File and CLI checks passed: " . $old['version'] . ' -> ' . $new['version'] . PHP_EOL;
}

function setPhase(string $work, array &$state, string $phase): void
{
    $state['phase'] = $phase;
    persist("$work/state.json", $state);
    echo "Phase: $phase\n";
}

function stateDir(string $site): string
{
    return dirname($site) . '/.evo-update-' . basename($site);
}

function update(string $verb, string $arg): void
{
    clearstatcache(true);
    $plan = in_array($verb, ['plan', 'apply'], true);
    $op = $plan ? readPlan($arg) : [];
    $site = $plan ? $op['site'] : realpath(dirname($arg)) . '/' . basename($arg);
    $base = stateDir($site);
    if ($verb === 'plan') {
        checkFiles($op);
        databaseWorker('preflight', $op, '');
        return;
    }
    if (!is_dir($base)) {
        if ($verb !== 'apply') {
            fail('No update recorded for this site');
        }
        mkdir($base, 0700);
    }
    if (is_link($base) || (fileperms($base) & 0077)) {
        fail('Expected a private updater directory');
    }
    $lock = fopen("$base/lock", 'c');
    if (!flock($lock, ($verb === 'status' ? LOCK_SH : LOCK_EX) | LOCK_NB)) {
        fail('Another operation is running for this site');
    }
    $GLOBALS['updateLock'] = $lock;
    $stateFile = "$base/state.json";
    $state = is_file($stateFile) ? jsonFile($stateFile) : [];
    if ($verb === 'status') {
        echo json_encode($state, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL;
        return;
    }
    if ($verb === 'apply') {
        if ($state && !in_array($state['phase'], ['done', 'restored'], true)) {
            fail('Unfinished update; use status, resume or restore');
        }
        checkFiles($op);
        databaseWorker('preflight', $op, '');
        $id = bin2hex(random_bytes(8));
        $work = "$base/$id";
        mkdir($work, 0700);
        $op['stage'] = dirname($site) . '/evo-release-' . $id;
        persist("$work/plan.json", $op);
        $state = ['operation' => $id, 'phase' => 'prepared'];
        setPhase($base, $state, 'prepared');
    } else {
        if (!$state) {
            fail('No saved operation');
        }
        $work = "$base/" . $state['operation'];
        $op = jsonFile("$work/plan.json");
    }
    $phase = $state['phase'];
    if ($verb === 'restore' || $phase === 'restoring') {
        if (in_array($phase, ['done', 'opening', 'restored'], true)) {
            fail('Traffic may already have written to the new release; automatic restore is disabled');
        }
        setPhase($base, $state, 'restoring');
        hook($op, 'close');
        switchTo($site, $op['stage'], $op['old']);
        hook($op, 'check-old');
        hook($op, 'open');
        setPhase($base, $state, 'restored');
        return;
    }
    if (in_array($phase, ['restored', 'done'], true)) {
        echo "Operation already $phase\n";
        return;
    }
    if ($phase === 'prepared') {
        verifyRelease($op['target'], $op['target_sha256'], true);
        verifyRelease($op['source'], $op['source_sha256'], false);
        if (realpath($site) !== $op['old']) {
            fail('Active release changed');
        }
        // Prepare the immutable distribution while the current site is serving requests.
        // A partially created stage is retained for inspection; never merge into it.
        if (file_exists($op['stage'])) {
            fail('Partial candidate directory; restore the old site before starting a fresh operation');
        }
        mkdir($op['stage'], 0700);
        run(['rsync', '-a', $op['target'] . '/', $op['stage'] . '/']);
        if (fingerprint($op['stage']) !== $op['target_sha256']) {
            fail('Staged distribution differs from pinned target');
        }
        hook($op, 'close');
        clearstatcache(true);
        if (!is_link($site) || realpath($site) !== $op['old']) {
            fail('Active release changed during preparation');
        }
        siteFiles($op['old'], $op['source'], $op['target'], $op['stage']);
        // Installer scripts stay in the private distribution for migrations only.
        run(['rm', '-r', $op['stage'] . '/install']);
        chmod($op['stage'], fileperms($op['old']) & 0777);
        setPhase($base, $state, 'copying-database');
        worker($work, 'clone');
        setPhase($base, $state, 'migrating');
        worker($work, 'migrate');
        setPhase($base, $state, 'ready');
    } elseif (in_array($phase, ['copying-database', 'migrating'], true)) {
        fail('Interrupted database work. The original database is intact. Use restore; retry with a new empty database');
    }
    if ($state['phase'] === 'ready') {
        hook($op, 'close');
        switchTo($site, $op['old'], $op['stage']);
        setPhase($base, $state, 'checking');
    }
    if ($state['phase'] === 'checking') {
        worker($work, 'verify');
        hook($op, 'check-new');
        setPhase($base, $state, 'opening');
    }
    if ($state['phase'] === 'opening') {
        hook($op, 'open');
        setPhase($base, $state, 'done');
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
    if ($verb === 'worker' && $argc === 5 && in_array($argv[3], ['clone', 'migrate', 'verify'], true)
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
        fwrite(STDERR, "Usage: php update.php build OUTPUT.phar | fingerprint RELEASE | plan|apply PLAN.json | status|resume|restore SITE_LINK\n");
        exit(64);
    }
} catch (Throwable $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(1);
}
