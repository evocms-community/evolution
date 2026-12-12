<?php

namespace EvolutionCMS\Services\ManagerFiles;

use EvolutionCMS\Core;

final class Policy
{
    public readonly string $root;

    public function __construct(private Core $evo, string $root, public readonly string $profile, private array $config = [])
    {
        $this->authenticate();
        $root = realpath($root);
        if ($root === false || !is_dir($root)) {
            throw new FileException('NOT_FOUND', 'Файловый корень не найден.', 404);
        }
        $this->root = rtrim(str_replace('\\', '/', $root), '/');
    }

    private function authenticate(): void
    {
        // hasPermission() в CLI возвращает true; это не менеджерская сессия.
        if (PHP_SAPI === 'cli' || empty($_SESSION['mgrValidated']) || ($_SESSION['usertype'] ?? '') !== 'manager'
            || !$this->evo->getLoginUserID('mgr')) {
            throw new FileException('AUTH_REQUIRED', 'Требуется вход в менеджер.', 401);
        }
        if (!$this->evo->hasPermission('access_permissions', 'mgr')) {
            throw new FileException('FORBIDDEN', 'Доступ к менеджеру запрещён.', 403);
        }
        $permission = match ($this->profile) {
            'images' => 'assets_images',
            'files' => 'assets_files',
            default => 'file_manager',
        };
        if (!$this->evo->hasPermission('file_manager', 'mgr') && !$this->evo->hasPermission($permission, 'mgr')) {
            throw new FileException('FORBIDDEN', 'Недостаточно файловых прав.', 403);
        }
        if ($this->config['disabled'] ?? false) {
            throw new FileException('FORBIDDEN', 'Файловый браузер отключён.', 403);
        }
    }

    public static function within(string $root, string $path): bool
    {
        $root = rtrim(str_replace('\\', '/', $root), '/');
        $path = rtrim(str_replace('\\', '/', $path), '/');
        if (DIRECTORY_SEPARATOR === '\\') {
            $root = strtolower($root);
            $path = strtolower($path);
        }
        return $root === $path || str_starts_with($path, $root . '/');
    }

    public static function relative(string $path): string
    {
        if (!mb_check_encoding($path, 'UTF-8') || str_starts_with($path, '/') || str_contains($path, '\\') || str_contains($path, ':')
            || preg_match('/[\x00-\x1f\x7f]/', $path)) {
            throw new FileException('INVALID_PATH', 'Недопустимый путь.');
        }
        foreach (explode('/', $path) as $part) {
            if ($part === '.' || $part === '..' || ($part !== '' && (str_ends_with($part, '.') || str_ends_with($part, ' ')))
                || preg_match('/^(?:CON|PRN|AUX|NUL|COM[1-9]|LPT[1-9])(?:\.|$)/i', $part)
                || strpbrk($part, '<>"|?*') !== false) {
                throw new FileException('INVALID_PATH', 'Недопустимый путь.');
            }
        }
        return preg_replace('~/+~', '/', rtrim($path, '/'));
    }

    public static function name(string $name): string
    {
        if ($name === '' || str_contains($name, '/') || str_starts_with($name, '.') || self::relative($name) !== $name) {
            throw new FileException('INVALID_PATH', 'Недопустимое имя файла или каталога.');
        }
        return $name;
    }

    public function path(string $relative, string $action = 'read', bool $directory = false): string
    {
        $this->authenticate();
        $relative = self::relative($relative);
        $path = $this->root;
        foreach ($relative === '' ? [] : explode('/', $relative) as $part) {
            $path .= '/' . $part;
            if (is_link($path)) {
                throw new FileException('FORBIDDEN', 'Ссылки в файловом пути запрещены.', 403);
            }
        }
        $actual = realpath(file_exists($path) ? $path : dirname($path));
        if ($actual === false || !self::within($this->root, $actual)) {
            throw new FileException('INVALID_PATH', 'Путь находится вне файлового корня.');
        }
        $base = rtrim(str_replace('\\', '/', MODX_BASE_PATH), '/');
        $denied = [EVO_CORE_PATH, MODX_MANAGER_PATH, "$base/assets/backup", "$base/temp/backup"];
        foreach ($denied as $blocked) {
            $blocked = realpath($blocked) ?: $blocked;
            if (self::within($blocked, $path)) {
                throw new FileException('FORBIDDEN', 'Служебный каталог недоступен.', 403);
            }
        }
        foreach (explode('/', $relative) as $part) {
            if (str_starts_with($part, '.') || in_array(strtolower($part), ['config.php'], true)) {
                throw new FileException('FORBIDDEN', 'Служебный файл недоступен.', 403);
            }
        }
        foreach (['templates' => 'save_template', 'plugins' => 'save_plugin', 'snippets' => 'save_snippet',
            'modules' => 'save_module', 'cache' => 'empty_cache', 'import' => 'import_static', 'export' => 'export_static'] as $folder => $permission) {
            foreach (["$base/assets/$folder", "$base/temp/$folder"] as $protected) {
                $protected = realpath($protected) ?: $protected;
                if (self::within($protected, $path) && !$this->evo->hasPermission($permission, 'mgr')) {
                    throw new FileException('FORBIDDEN', 'Недостаточно прав на этот каталог.', 403);
                }
            }
        }
        if ($action !== 'read') {
            if ($relative === '') {
                throw new FileException('FORBIDDEN', 'Нельзя изменять файловый корень.', 403);
            }
            $key = $directory ? 'dirs' : 'files';
            $legacyAction = match ($action) { 'write' => 'upload', default => $action };
            if (isset($this->config['access'][$key][$legacyAction]) && !$this->config['access'][$key][$legacyAction]) {
                throw new FileException('FORBIDDEN', 'Операция запрещена настройками браузера.', 403);
            }
        }
        return $path;
    }

    public function relativePath(string $absolute): string
    {
        $absolute = str_replace('\\', '/', $absolute);
        if (!self::within($this->root, $absolute)) {
            throw new FileException('INVALID_PATH', 'Путь находится вне файлового корня.');
        }
        return ltrim(substr($absolute, strlen($this->root)), '/');
    }
}
