<?php

declare(strict_types=1);

namespace EvoUpdate;

use RuntimeException;

function fail(string $message): never
{
    throw new RuntimeException($message);
}

function jsonFile(string $path): array
{
    return json_decode(file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);
}

function persist(string $path, array $value): void
{
    $temp = tempnam(dirname($path), '.state-');
    try {
        file_put_contents($temp, json_encode($value, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . PHP_EOL);
        chmod($temp, 0600);
        rename($temp, $path);
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

// Порядок обхода входит в отпечаток распакованного дистрибутива.
function entries(string $root, string $sub = '', array $skip = []): \Generator
{
    foreach (scandir($root . '/' . $sub) as $name) {
        if ($name === '.' || $name === '..') {
            continue;
        }
        $path = $sub === '' ? $name : "$sub/$name";
        if (in_array($path, $skip, true)) {
            continue;
        }
        $file = "$root/$path";
        if (is_link($file) || (!is_dir($file) && !is_file($file))) {
            fail("Неподдерживаемый тип файла: $path");
        }
        yield $path => is_dir($file);
        if (is_dir($file)) {
            yield from entries($root, $path, $skip);
        }
    }
}

function fingerprint(string $root): string
{
    $hash = hash_init('sha256');
    foreach (entries($root) as $path => $dir) {
        $digest = $dir ? 'dir' : hash_file('sha256', "$root/$path");
        hash_update($hash, $path . "\0" . (fileperms("$root/$path") & 0777) . "\0" . $digest . "\0");
    }
    return hash_final($hash);
}

function packageMap(array $packages): array
{
    $map = [];
    foreach ($packages as $package) {
        $map[$package['name']] = [$package['version'], $package['dist']['reference'] ?? $package['source']['reference'] ?? null];
    }
    ksort($map);
    return $map;
}

function verifyVendor(string $root): void
{
    $lock = jsonFile("$root/core/composer.lock");
    $installed = jsonFile("$root/core/vendor/composer/installed.json");
    $packages = $lock['packages'];
    if ($installed['dev'] ?? false) {
        $packages = array_merge($packages, $lock['packages-dev'] ?? []);
    }
    if (packageMap($packages) !== packageMap($installed['packages'])) {
        fail("Установленные пакеты расходятся с lock: $root");
    }
}

function verifyRelease(string $root, string $expected): void
{
    if (!hash_equals($expected, fingerprint($root))) {
        fail("Изменился дистрибутив: $root");
    }
    foreach (['index.php', 'core/composer.json', 'core/composer.lock', 'install/index.php'] as $required) {
        if (!is_file("$root/$required")) {
            fail("Неполный дистрибутив: $required");
        }
    }
    foreach (['core/.install', 'core/custom/.env', 'core/config/database/connections/default.php', '.git'] as $private) {
        if (file_exists("$root/$private")) {
            fail("В дистрибутиве найдены настройки установленного сайта: $private");
        }
    }
}

function releaseFiles(string $root): array
{
    $skip = ['install', 'core/vendor', 'core/storage/bootstrap', 'core/storage/cache', 'core/storage/blade'];
    $files = [];
    foreach (entries($root, '', $skip) as $path => $dir) {
        if (!$dir) {
            $files[$path] = hash_file('sha256', "$root/$path");
        }
    }
    return $files;
}

function plainPath(string $site, string $path): void
{
    $current = $site;
    foreach (explode('/', $path) as $part) {
        $current .= '/' . $part;
        if (is_link($current)) {
            fail("Обновление не поддерживает ссылки в пути: $path");
        }
    }
}

function fileChanges(array $op): array
{
    $site = $op['site'];
    foreach (['core', 'manager', 'install', 'core/vendor', 'core/storage/bootstrap', 'core/storage/cache', 'core/storage/blade', 'assets/cache'] as $path) {
        plainPath($site, $path);
    }
    if (!is_file("$site/core/.install") || !is_file("$site/core/vendor/autoload.php")) {
        fail('Ожидается установленный сайт с зависимостями');
    }
    $source = releaseFiles($op['source']);
    $target = releaseFiles($op['target']);
    foreach (array_unique(array_merge(array_keys($source), array_keys($target))) as $path) {
        plainPath($site, $path);
    }
    foreach ($source as $path => $hash) {
        // Сайт с пакетами в custom имеет собственный согласованный lock.
        if ($path === 'core/composer.lock') {
            continue;
        }
        if (!is_file("$site/$path") || is_link("$site/$path") || hash_file('sha256', "$site/$path") !== $hash) {
            fail("Изменён или отсутствует штатный файл: $path");
        }
    }
    $changes = [];
    foreach (array_unique(array_merge(array_keys($source), array_keys($target))) as $path) {
        if (isset($target[$path]) && !isset($source[$path]) && file_exists("$site/$path")) {
            fail("Новый файл ядра совпал с пользовательским: $path");
        }
        if (is_link("$site/$path") || is_dir("$site/$path")) {
            fail("Вместо файла найден каталог или ссылка: $path");
        }
        if (($source[$path] ?? null) !== ($target[$path] ?? null)
            || in_array($path, ['core/composer.json', 'core/composer.lock'], true)) {
            $changes[$path] = [
                'exists' => is_file("$site/$path"),
                'mode' => is_file("$site/$path") ? fileperms("$site/$path") & 0777 : null,
                'target' => $target[$path] ?? null,
            ];
        }
    }
    // После обновления старый веб-установщик также убирается из document root.
    if (is_dir("$site/install")) {
        foreach (entries($site, 'install') as $path => $dir) {
            if (!$dir) {
                if (!is_file($op['source'] . "/$path")
                    || hash_file('sha256', "$site/$path") !== hash_file('sha256', $op['source'] . "/$path")) {
                    fail("Изменён файл старого установщика: $path");
                }
                $changes[$path] = ['exists' => true, 'mode' => fileperms("$site/$path") & 0777, 'target' => null];
            }
        }
    }
    return $changes;
}

function operationTemp(string $to, string $work): string
{
    return dirname($to) . '/.evo-' . basename($work) . '-' . hash('sha256', $to);
}

function copyFile(string $from, string $to, int $mode, ?string $temporary = null): void
{
    if (!is_dir(dirname($to))) {
        mkdir(dirname($to), 0755, true);
    }
    $temp = $temporary ?? tempnam(dirname($to), '.evo-file-');
    if ($temporary !== null && file_exists($temp)) {
        unlink($temp);
    }
    try {
        copy($from, $temp);
        chmod($temp, $mode);
        rename($temp, $to);
    } finally {
        if (is_file($temp)) {
            unlink($temp);
        }
    }
}

function backupFiles(array $op, string $work): void
{
    $changes = fileChanges($op);
    foreach ($changes as $path => $change) {
        if ($change['exists']) {
            copyFile($op['site'] . "/$path", "$work/files/$path", $change['mode']);
        }
    }
    // Манифест публикуется после всех копий и до первого изменения сайта.
    persist("$work/files.json", $changes);
}

function writeRelease(array $op, string $work, bool $restore): void
{
    foreach (jsonFile("$work/files.json") as $path => $change) {
        if (!$restore && in_array($path, ['core/composer.json', 'core/composer.lock'], true)) {
            continue;
        }
        $from = $restore ? "$work/files/$path" : $op['target'] . "/$path";
        $to = $op['site'] . "/$path";
        $temporary = operationTemp($to, $work);
        if (is_file($temporary)) {
            unlink($temporary);
        }
        $present = $restore ? $change['exists'] : $change['target'] !== null;
        if ($present) {
            $mode = $restore ? $change['mode'] : fileperms($from) & 0777;
            copyFile($from, $to, $mode, $temporary);
        } elseif (file_exists($to)) {
            unlink($to);
        }
    }
}

function removeTree(string $path): void
{
    if (is_link($path) || is_file($path)) {
        unlink($path);
    } elseif (is_dir($path)) {
        foreach (scandir($path) as $name) {
            if ($name !== '.' && $name !== '..') {
                removeTree("$path/$name");
            }
        }
        rmdir($path);
    }
}

function clearCaches(string $site): void
{
    foreach (['core/storage/bootstrap', 'core/storage/cache', 'core/storage/blade'] as $directory) {
        if (is_dir("$site/$directory")) {
            foreach (scandir("$site/$directory") as $name) {
                if ($name !== '.' && $name !== '..' && $name !== '.gitignore') {
                    removeTree("$site/$directory/$name");
                }
            }
        }
    }
    foreach (glob("$site/assets/cache/*") as $file) {
        if (preg_match('~/(?:site(?:Cache|Publishing)\.idx\.php|[^/]+\.pageCache\.php)$~D', $file)) {
            unlink($file);
        }
    }
}

function migrations(string $root): array
{
    $files = glob("$root/install/stubs/migrations/*.php");
    if (!$files) {
        fail("В дистрибутиве отсутствуют миграции: $root");
    }
    return array_map(static fn ($file) => basename($file, '.php'), $files);
}
