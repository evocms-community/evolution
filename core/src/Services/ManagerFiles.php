<?php

namespace EvolutionCMS\Services;

use EvolutionCMS\Core;
use EvolutionCMS\Services\ManagerFiles\FileException;
use EvolutionCMS\Services\ManagerFiles\LegacyEvents;
use EvolutionCMS\Services\ManagerFiles\Policy;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Mime\MimeTypes;

final class ManagerFiles
{
    private Policy $policy;
    private LegacyEvents $events;
    private $disk;

    private function __construct(private Core $evo, string $root, private string $profile, private array $config, private string $url = '')
    {
        $this->policy = new Policy($evo, $root, $profile, $config);
        $this->events = new LegacyEvents($evo, $profile !== 'manager');
        $this->disk = Storage::build(['driver' => 'local', 'root' => $this->policy->root, 'throw' => true, 'links' => 'skip',
            'permissions' => ['file' => ['public' => $this->fileMode(), 'private' => $this->fileMode()],
                'dir' => ['public' => $this->dirMode(), 'private' => $this->dirMode()]]]);
    }

    public static function manager(?Core $evo = null): self
    {
        $evo ??= evolutionCMS();
        return new self($evo, $evo->getConfig('filemanager_path', MODX_BASE_PATH), 'manager', []);
    }

    public static function browser(array $config, string $type, ?Core $evo = null): self
    {
        $type = ['image' => 'images', 'file' => 'files'][$type] ?? $type;
        if (!in_array($type, ['images', 'files', 'media'], true)) {
            throw new FileException('FORBIDDEN', 'Неизвестный тип файлового корня.', 403);
        }
        $evo ??= evolutionCMS();
        $parent = new Policy($evo, $config['uploadDir'], $type, $config);
        $root = $parent->path($type);
        if (!is_dir($root)) {
            $parent->path($type, 'create', true);
            Storage::build(['driver' => 'local', 'root' => $parent->root, 'throw' => true])->makeDirectory($type);
        }
        return new self($evo, $root, $type, $config,
            rtrim($config['uploadURL'], '/') . '/' . $type);
    }

    public function relative(string $absolute): string { return $this->policy->relativePath($absolute); }
    public function path(string $relative, string $action = 'read', bool $directory = false): string
    {
        return $this->policy->path($relative, $action, $directory);
    }

    private function fileMode(): int { return $this->config['filePerms'] ?? octdec($this->evo->getConfig('new_file_permissions', '0644')); }
    private function dirMode(): int { return $this->config['dirPerms'] ?? octdec($this->evo->getConfig('new_folder_permissions', '0755')); }

    private function locked(callable $operation): mixed
    {
        // Один lock сайта также покрывает перекрывающиеся физические корни.
        $directory = EVO_STORAGE_PATH . 'manager-files';
        if (!is_dir($directory) && !mkdir($directory, 0700, true) && !is_dir($directory)) {
            throw new FileException('STORAGE_UNAVAILABLE', 'Не удалось открыть файловое хранилище.', 503);
        }
        if (DIRECTORY_SEPARATOR !== '\\') chmod($directory, 0700);
        $lock = fopen($directory . '/operations.lock', 'c');
        $deadline = microtime(true) + 5;
        $acquired = false;
        while (is_resource($lock) && !($acquired = flock($lock, LOCK_EX | LOCK_NB)) && microtime(true) < $deadline) usleep(10000);
        if (!$acquired) {
            if (is_resource($lock)) fclose($lock);
            throw new FileException('LOCK_BUSY', 'Файловая операция уже выполняется.', 503);
        }
        try {
            return $operation();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function listing(string $directory = '', int $limit = 10000): array
    {
        $path = $this->path($directory);
        if (!is_dir($path)) throw new FileException('NOT_FOUND', 'Каталог не найден.', 404);
        $entries = [];
        $seen = 0;
        foreach ($this->disk->getDriver()->listContents($directory, false) as $entry) {
            if (++$seen > min($limit, 10000)) throw new FileException('DIRECTORY_TOO_LARGE', 'В каталоге слишком много записей.');
            try {
                $this->path($entry->path());
                $entries[] = $this->entry($entry->path());
            } catch (FileException $error) {
                if ($error->errorCode !== 'FORBIDDEN') throw $error;
            }
        }
        usort($entries, static fn ($a, $b) => [$a['kind'] !== 'directory', $a['name']] <=> [$b['kind'] !== 'directory', $b['name']]);
        return $entries;
    }

    public function stat(string $relative): array
    {
        $path = $this->path($relative);
        if (!file_exists($path)) throw new FileException('NOT_FOUND', 'Файл не найден.', 404);
        return $this->entry($relative);
    }

    private function entry(string $relative): array
    {
        $path = $this->path($relative);
        $kind = is_dir($path) ? 'directory' : 'file';
        $value = Policy::within(MODX_BASE_PATH, $path) ? ltrim(substr($path, strlen(rtrim(MODX_BASE_PATH, '/\\'))), '/') : null;
        $url = $value !== null ? rtrim(MODX_SITE_URL, '/') . '/' . implode('/', array_map('rawurlencode', explode('/', $value)))
            : ($this->url !== '' ? $this->url . '/' . implode('/', array_map('rawurlencode', explode('/', $relative))) : null);
        return ['path' => $relative, 'name' => basename($path), 'kind' => $kind,
            'size' => $kind === 'file' ? filesize($path) : 0, 'mtime' => filemtime($path),
            'value' => $value ?? $url, 'url' => $url, 'readable' => is_readable($path), 'writable' => is_writable($path)];
    }

    private function allowedName(string $name): void
    {
        Policy::name($name);
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $extensions = $this->profile === 'manager'
            ? implode(',', [$this->evo->getConfig('upload_images'), $this->evo->getConfig('upload_files'), $this->evo->getConfig('upload_media')])
            : ($this->config['types'][$this->profile] ?? '');
        $allowed = preg_split('/[\s,]+/', strtolower($extensions), -1, PREG_SPLIT_NO_EMPTY);
        $denied = preg_split('/[\s,]+/', strtolower($this->config['deniedExts'] ?? ''), -1, PREG_SPLIT_NO_EMPTY);
        $denied = array_merge($denied, ['php','phar','phtml','phps','php3','php4','php5','php7','php8','cgi','pl','exe','com','msi','bat']);
        if ($extension === '' || !in_array($extension, $allowed, true) || in_array($extension, $denied, true)) {
            throw new FileException('INVALID_FILE', 'Расширение файла не разрешено.');
        }
    }

    private function validateUpload(array $file): void
    {
        if (($file['error'] ?? UPLOAD_ERR_OK) !== UPLOAD_ERR_OK || !is_file($file['tmp_name']) || is_link($file['tmp_name'])) {
            throw new FileException('INVALID_FILE', 'Загрузка файла не завершена.');
        }
        $this->allowedName($file['name']);
        $limit = (int) ($this->config['maxfilesize'] ?? $this->evo->getConfig('upload_maxsize', 3145728));
        if (filesize($file['tmp_name']) > $limit) throw new FileException('UPLOAD_TOO_LARGE', 'Файл превышает допустимый размер.', 413);
        $this->validateContent($file['tmp_name'], $file['name']);
    }

    private function validateContent(string $source, string $name): void
    {
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $mimes = MimeTypes::getDefault()->getMimeTypes($extension);
        // MIME офисных контейнеров зависит от базы libmagic площадки.
        if (in_array($extension, ['docx', 'xlsx', 'pptx', 'odt', 'ods', 'odp'], true)) $mimes[] = 'application/zip';
        if ($mimes !== []) {
            try {
                Validator::make(['file' => new File($source)], ['file' => ['mimetypes:' . implode(',', array_unique($mimes))]])->validate();
            } catch (\Illuminate\Validation\ValidationException $error) {
                throw new FileException('INVALID_FILE', 'Содержимое файла не соответствует разрешённому типу.');
            }
        }
    }

    private function cleanName(string $name): string
    {
        if ($this->profile === 'manager' && $this->evo->getConfig('clean_uploaded_filename') == 1) {
            $name = implode('.', array_map(fn ($part) => $this->evo->stripAlias($part, 'file_manager'), explode('.', $name)));
        }
        return Policy::name($name);
    }

    private function publish(string $relative, $stream, string $collision): string
    {
        $to = $this->path($relative, 'write');
        if (!in_array($collision, ['fail', 'rename', 'replace'], true)) throw new FileException('INVALID_FILE', 'Неизвестный режим совпадения имён.');
        if ($collision === 'rename') {
            $original = $relative;
            $stem = pathinfo($original, PATHINFO_FILENAME);
            $extension = substr(basename($original), strlen($stem));
            for ($i = 1; file_exists($to); $i++) {
                $relative = (dirname($original) === '.' ? '' : dirname($original) . '/') . "$stem($i)$extension";
                $to = $this->path($relative, 'write');
            }
        } elseif (file_exists($to) && $collision === 'fail') {
            throw new FileException('FILE_EXISTS', 'Файл с таким именем уже существует.', 409);
        }
        if (is_dir($to)) throw new FileException('FILE_EXISTS', 'Такой каталог уже существует.', 409);
        $temporary = tempnam(dirname($to), '.evo-upload-');
        if ($temporary === false || realpath(dirname($temporary)) !== realpath(dirname($to))) {
            if ($temporary !== false) unlink($temporary);
            throw new FileException('STORAGE_UNAVAILABLE', 'Не удалось подготовить запись файла.', 503);
        }
        $tempRelative = $this->relative($temporary);
        try {
            $this->disk->put($tempRelative, $stream);
            if (DIRECTORY_SEPARATOR !== '\\' && !chmod($temporary, $this->fileMode())) throw new FileException('STORAGE_UNAVAILABLE', 'Не удалось установить права файла.', 503);
            $this->path($relative, 'write');
            $this->disk->move($tempRelative, $relative);
            clearstatcache(true, $to);
        } finally {
            if (is_file($temporary)) unlink($temporary);
        }
        return $relative;
    }

    public function upload(string $directory, array $file, ?string $collision = null, ?callable $normalize = null): array
    {
        $absolute = $this->path($directory);
        $file['name'] = $this->cleanName($file['name']);
        $this->path(($directory === '' ? '' : "$directory/") . $file['name'], 'write');
        $this->validateUpload($file);
        $this->events->before('upload', ['file' => &$file, 'filepath' => realpath($absolute)]);
        if ($normalize !== null) $file['name'] = $normalize($file['name']);
        $this->validateUpload($file);
        $collision ??= $this->profile === 'manager' ? 'replace' : 'rename';
        $relative = $this->locked(function () use ($directory, $file, $collision) {
            $stream = fopen($file['tmp_name'], 'rb');
            try { return $this->publish(($directory === '' ? '' : "$directory/") . $file['name'], $stream, $collision); }
            finally { if (is_resource($stream)) fclose($stream); }
        });
        $entry = $this->entry($relative);
        $entry['warnings'] = $this->events->after('upload', ['filepath' => realpath(dirname($this->path($relative))), 'filename' => basename($relative)]);
        return $entry;
    }

    public function createDirectory(string $parent, string $name): array
    {
        $relative = ($parent === '' ? '' : "$parent/") . Policy::name($name);
        return $this->locked(function () use ($relative) {
            $path = $this->path($relative, 'create', true);
            if (file_exists($path)) throw new FileException('FILE_EXISTS', 'Каталог уже существует.', 409);
            $this->disk->makeDirectory($relative);
            if (DIRECTORY_SEPARATOR !== '\\') chmod($path, $this->dirMode());
            return $this->entry($relative);
        });
    }

    private function checkTree(string $relative, string $action): void
    {
        $this->path($relative, $action, true);
        $seen = 0;
        foreach ($this->disk->getDriver()->listContents($relative, true) as $entry) {
            if (++$seen > 2000) throw new FileException('DIRECTORY_TOO_LARGE', 'Для этой операции каталог слишком большой.');
            $this->path($entry->path(), $action, $entry->isDir());
        }
    }

    public function rename(string $relative, string $name): array
    {
        $source = $this->path($relative, 'rename', is_dir($this->path($relative)));
        if (!file_exists($source)) throw new FileException('NOT_FOUND', 'Файл или каталог не найден.', 404);
        $directory = is_dir($source);
        $name = Policy::name($name);
        $params = ['element' => $directory ? 'dir' : 'file', 'filepath' => $directory ? realpath($source) : dirname($source), 'newname' => &$name];
        if (!$directory) $params['filename'] = basename($relative);
        $this->events->before('rename', $params);
        return $this->locked(function () use ($relative, $source, $directory, &$name, $params) {
            Policy::name($name);
            $target = (dirname($relative) === '.' ? '' : dirname($relative) . '/') . $name;
            $this->path($relative, 'rename', $directory);
            $to = $this->path($target, 'rename', $directory);
            if (!$directory) {
                $this->allowedName($name);
                $this->validateContent($source, $name);
                if (($this->config['denyExtensionRename'] ?? false) && pathinfo($relative, PATHINFO_EXTENSION) !== pathinfo($name, PATHINFO_EXTENSION)) {
                    throw new FileException('INVALID_FILE', 'Изменение расширения запрещено.');
                }
            } else $this->checkTree($relative, 'rename');
            if (file_exists($to)) throw new FileException('FILE_EXISTS', 'Такое имя уже существует.', 409);
            $this->disk->move($relative, $target);
            $after = $params;
            if ($directory) $after['filepath'] = realpath($source);
            $entry = $this->entry($target);
            $entry['warnings'] = $this->events->after('rename', $after);
            return $entry;
        });
    }

    public function delete(string $relative, bool $recursive = false): void
    {
        $source = $this->path($relative);
        if (!file_exists($source)) throw new FileException('NOT_FOUND', 'Файл или каталог не найден.', 404);
        $directory = is_dir($source);
        $this->path($relative, 'delete', $directory);
        $params = ['element' => $directory ? 'dir' : 'file', 'filepath' => $directory ? realpath($source) : dirname($source)];
        if (!$directory) $params['filename'] = basename($relative);
        $this->events->before('delete', $params);
        $this->locked(function () use ($relative, $directory, $recursive) {
            $this->path($relative, 'delete', $directory);
            if ($directory) {
                $this->checkTree($relative, 'delete');
                if (!$recursive && $this->listing($relative) !== []) throw new FileException('DIRECTORY_NOT_EMPTY', 'Каталог не пуст.');
                $this->disk->deleteDirectory($relative);
            } else $this->disk->delete($relative);
        });
        if ($directory) $params['filepath'] = realpath($source);
        $this->events->after('delete', $params);
    }

    public function transfer(string $relative, string $destination, bool $move = false): array
    {
        $action = $move ? 'move' : 'copy';
        $source = $this->path($relative, $action);
        if (!is_file($source)) throw new FileException('INVALID_FILE', 'Операция поддерживается только для файла.');
        $this->allowedName(basename($destination));
        $this->validateContent($source, basename($destination));
        $to = $this->path($destination, 'write');
        if ($move) $this->path($relative, 'delete');
        $params = ['oldpath' => $source, 'filename' => basename($source), 'newpath' => realpath(dirname($to))];
        $this->events->before($action, $params);
        $this->locked(function () use ($relative, $destination, $action, $move) {
            $source = $this->path($relative, $action);
            if ($move) $this->path($relative, 'delete');
            $to = $this->path($destination, 'write');
            if (file_exists($to)) throw new FileException('FILE_EXISTS', 'Файл с таким именем уже существует.', 409);
            if ($move) $this->disk->move($relative, $destination);
            else {
                $stream = $this->disk->readStream($relative);
                try { $this->publish($destination, $stream, 'fail'); } finally { if (is_resource($stream)) fclose($stream); }
            }
        });
        $entry = $this->entry($destination);
        $entry['warnings'] = $this->events->after($action, $params);
        return $entry;
    }

    public function readStream(string $relative)
    {
        if (!is_file($this->path($relative))) throw new FileException('NOT_FOUND', 'Файл не найден.', 404);
        return $this->disk->readStream($relative);
    }

    public function readText(string $relative): array
    {
        $path = $this->path($relative);
        if (!is_file($path)) throw new FileException('NOT_FOUND', 'Файл не найден.', 404);
        if (filesize($path) > 1048576) throw new FileException('UPLOAD_TOO_LARGE', 'Файл слишком большой для редактора.', 413);
        $this->textName($relative);
        $contents = $this->disk->get($relative);
        if (!mb_check_encoding($contents, 'UTF-8')) throw new FileException('INVALID_FILE', 'Редактор поддерживает текст UTF-8.');
        return ['content' => $contents, 'version' => hash('sha256', $contents)];
    }

    private function textName(string $relative): void
    {
        $path = $this->path($relative);
        if (strtolower(pathinfo($relative, PATHINFO_EXTENSION)) === 'php') {
            $codeRoot = false;
            foreach (['templates', 'plugins', 'snippets', 'modules'] as $folder) {
                $codeRoot = $codeRoot || Policy::within(MODX_BASE_PATH . 'assets/' . $folder, $path);
            }
            if (!$codeRoot) throw new FileException('FORBIDDEN', 'Код редактируется только в разрешённых каталогах расширений.', 403);
        }
        if ($this->profile !== 'manager' || !$this->evo->hasPermission('file_manager', 'mgr')
            || !in_array(strtolower(pathinfo($relative, PATHINFO_EXTENSION)), ['txt','php','tpl','less','sass','scss','shtml','html','htm','xml','js','css','json','ini'], true)) {
            throw new FileException('FORBIDDEN', 'Редактирование этого файла запрещено.', 403);
        }
    }

    public function writeText(string $relative, string $text, ?string $version): array
    {
        $this->textName($relative);
        if (strlen($text) > 1048576 || !mb_check_encoding($text, 'UTF-8')) throw new FileException('INVALID_FILE', 'Недопустимый текст.');
        return $this->locked(function () use ($relative, $text, $version) {
            $path = $this->path($relative, 'write');
            if (is_file($path) && ($version === null || !hash_equals(hash_file('sha256', $path), $version))) {
                throw new FileException('FILE_CHANGED', 'Файл уже изменён. Откройте его заново.', 409);
            }
            $stream = fopen('php://temp', 'w+b');
            try { fwrite($stream, $text); rewind($stream); $this->publish($relative, $stream, 'replace'); }
            finally { fclose($stream); }
            return $this->entry($relative);
        });
    }
}
