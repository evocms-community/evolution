<?php

namespace EvolutionCMS\Controllers;

use EvolutionCMS\Services\ManagerFiles;
use EvolutionCMS\Services\ManagerFiles\FileException;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\HeaderUtils;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class ManagerFileApi
{
    public function handle(Request $request)
    {
        try {
            $operation = $request->input('operation', 'list');
            $reads = ['list', 'stat', 'readText', 'download'];
            if (!is_string($operation) || (!$request->isMethod('POST') && !in_array($operation, $reads, true))) {
                throw new FileException('METHOD_NOT_ALLOWED', 'Для изменения файлов требуется POST.', 405);
            }
            $volume = $request->input('volume', 'site');
            if ($volume === 'site') {
                $files = ManagerFiles::manager();
            } elseif (in_array($volume, ['images', 'files', 'media'], true)) {
                // Временный адаптер настроек старого браузера, включая OnFileBrowserInit.
                require MODX_MANAGER_PATH . 'media/browser/mcpuk/config.php';
                foreach ($_SESSION['KCFINDER'] ?? [] as $key => $value) {
                    if (!str_starts_with($key, '_') && array_key_exists($key, $_CONFIG)) $_CONFIG[$key] = $value;
                }
                $files = ManagerFiles::browser($_CONFIG, $volume);
            } else throw new FileException('FORBIDDEN', 'Неизвестный файловый корень.', 403);
            $path = $request->input('path', '');
            if (!is_string($path)) throw new FileException('INVALID_PATH', 'Недопустимый путь.');
            $data = match ($operation) {
                'list' => array_slice($files->listing($path), max(0, (int) $request->input('offset', 0)), max(1, min(200, (int) $request->input('limit', 100)))),
                'stat' => $files->stat($path),
                'mkdir' => $files->createDirectory($path, $this->string($request, 'name')),
                'rename' => $files->rename($path, $this->string($request, 'name')),
                'copy', 'move' => $files->transfer($path, $this->string($request, 'destination'), $operation === 'move'),
                'delete' => $files->delete($path),
                'readText' => $files->readText($path),
                'writeText' => $files->writeText($path, $this->string($request, 'content'), $request->input('version')),
                'upload' => $this->upload($files, $request, $path),
                'download' => null,
                default => throw new FileException('INVALID_OPERATION', 'Неизвестная файловая операция.'),
            };
            if ($operation === 'download') {
                $entry = $files->stat($path);
                $stream = $files->readStream($path);
                return new StreamedResponse(static function () use ($stream) {
                    try { fpassthru($stream); } finally { fclose($stream); }
                }, 200, ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff',
                    'Content-Disposition' => HeaderUtils::makeDisposition('attachment', $entry['name'], 'download'), 'Cache-Control' => 'no-store']);
            }
            return response()->json(['data' => $data], 200, ['Cache-Control' => 'no-store']);
        } catch (FileException $error) {
            return response()->json(['error' => ['code' => $error->errorCode, 'message' => $error->getMessage()]], $error->status, ['Cache-Control' => 'no-store']);
        } catch (\Throwable $error) {
            error_log('ManagerFileApi: ' . $error->getMessage());
            return response()->json(['error' => ['code' => 'STORAGE_UNAVAILABLE', 'message' => 'Не удалось выполнить файловую операцию.']], 503, ['Cache-Control' => 'no-store']);
        }
    }

    private function string(Request $request, string $key): string
    {
        $value = $request->input($key);
        if (!is_string($value)) throw new FileException('INVALID_FILE', 'Отсутствует или неверно задан параметр.');
        return $value;
    }

    private function upload(ManagerFiles $files, Request $request, string $directory): array
    {
        $file = $request->file('file');
        if (!$file instanceof \Symfony\Component\HttpFoundation\File\UploadedFile || !$file->isValid()) {
            throw new FileException('INVALID_FILE', 'Требуется загруженный файл.');
        }
        return $files->upload($directory, ['name' => $file->getClientOriginalName(), 'tmp_name' => $file->getPathname(),
            'error' => $file->getError(), 'type' => $file->getClientMimeType(), 'size' => $file->getSize()], 'fail');
    }
}
