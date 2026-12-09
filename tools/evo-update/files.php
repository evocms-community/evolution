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

// Sort each directory so the same unpacked release has the same identity on every host.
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
            fail("Unsupported file type: $path");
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
        $file = "$root/$path";
        $digest = $dir ? 'dir' : hash_file('sha256', $file);
        $mode = fileperms($file) & 0777;
        hash_update($hash, $path . "\0" . $mode . "\0" . $digest . "\0");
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

function verifyRelease(string $root, string $expected, bool $target): void
{
    if (!hash_equals($expected, fingerprint($root))) {
        fail("Release fingerprint differs: $root");
    }
    foreach (['index.php', 'core/composer.lock', 'core/vendor/autoload.php', 'install/index.php'] as $required) {
        if (!is_file("$root/$required")) {
            fail("Incomplete release: $required");
        }
    }
    foreach (['core/.install', 'core/custom/.env', 'core/config/database/connections/default.php', '.git'] as $private) {
        if (file_exists("$root/$private")) {
            fail("Expected a clean distribution; found $private");
        }
    }
    $lock = jsonFile("$root/core/composer.lock");
    $installed = jsonFile("$root/core/vendor/composer/installed.json");
    $packages = $lock['packages'];
    if (!$target && $installed['dev']) {
        $packages = array_merge($packages, $lock['packages-dev']);
    }
    if (packageMap($packages) !== packageMap($installed['packages'])) {
        fail("Installed packages differ from composer.lock: $root");
    }
}

function transient(string $path): bool
{
    return preg_match('~^assets/cache/(?:site(?:Cache|Publishing)\.idx\.php|[^/]+\.pageCache\.php)$~D', $path) === 1;
}

function siteFiles(string $live, string $source, string $target, ?string $stage): void
{
    $ignore = ['install', 'core/vendor', 'core/storage/bootstrap', 'core/storage/cache', 'core/storage/blade'];
    foreach (['.git', 'config.php', 'core/custom/define.php', 'core/custom/composer.json',
        'core/custom/.env', 'core/custom/config/database/default.php', 'core/custom/config/database/connections/default.php'] as $unsupported) {
        if (file_exists("$live/$unsupported") || is_link("$live/$unsupported")) {
            fail("Site needs a custom deployment: $unsupported");
        }
    }
    foreach ($ignore as $excluded) {
        if (is_link("$live/$excluded")) {
            fail("Site symlink requires a custom deployment: $excluded");
        }
    }
    if (!is_file("$live/core/config/database/connections/default.php") || !is_file("$live/core/.install") || !is_dir("$live/manager")) {
        fail('Expected an installed site with the standard core and manager paths');
    }
    foreach (['core/custom/config/database', 'core/custom/config/app'] as $directory) {
        if (is_dir("$live/$directory")) {
            foreach (entries("$live/$directory") as $file => $isDir) {
                if (!$isDir && str_ends_with($file, '.php') && !is_file("$source/$directory/$file")) {
                    fail("Custom application/database configuration: $directory/$file");
                }
            }
        }
    }
    if ($stage !== null) {
        foreach (['core/storage/blade', 'core/storage/cache', 'core/storage/bootstrap'] as $dir) {
            if (is_dir("$live/$dir") && is_dir("$stage/$dir")) {
                chmod("$stage/$dir", fileperms("$live/$dir") & 0777);
            }
        }
    }
    $installed = 'core/vendor/composer/installed.json';
    if (is_file("$live/$installed") && packageMap(jsonFile("$live/$installed")['packages']) !== packageMap(jsonFile("$source/$installed")['packages'])) {
        fail('Site has a different set of Composer packages');
    }
    foreach (entries($source, '', $ignore) as $path => $dir) {
        if (!$dir && (!is_file("$live/$path") || is_link("$live/$path") ||
            hash_file('sha256', "$live/$path") !== hash_file('sha256', "$source/$path"))) {
            fail("Missing or modified release file: $path");
        }
    }
    foreach (entries($live, '', $ignore) as $path => $dir) {
        if (transient($path)) {
            continue;
        }
        $src = "$live/$path";
        $stock = "$source/$path";
        $new = "$target/$path";
        if ($dir && is_file($new)) {
            fail("Local directory collides with target file: $path");
        }
        if ($dir && $stage !== null && is_dir("$stage/$path")) {
            chmod("$stage/$path", fileperms($src) & 0777);
        }
        if (file_exists($stock) && is_dir($stock) === $dir) {
            continue;
        }
        if (file_exists($new) && !($dir && is_dir($new))) {
            fail("Local path collides with target release: $path");
        }
        if ($stage === null) {
            continue;
        }
        $dst = "$stage/$path";
        if ($dir) {
            if (!is_dir($dst)) {
                mkdir($dst);
            }
        } else {
            copy($src, $dst);
        }
        chmod($dst, fileperms($src) & 0777);
    }
}

function migrations(string $root): array
{
    $files = glob("$root/install/stubs/migrations/*.php");
    if (!$files) {
        fail("Missing installer migrations in $root");
    }
    return array_map(static fn ($f) => basename($f, '.php'), $files);
}
