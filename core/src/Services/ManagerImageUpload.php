<?php

namespace EvolutionCMS\Services;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use League\Flysystem\FilesystemException;
use Symfony\Component\Filesystem\Path;
use Symfony\Component\HttpFoundation\File\File;
use Symfony\Component\Mime\MimeTypes;

final class ManagerImageUpload
{
    public static function isImageName(string $name): bool
    {
        $extensions = explode(',', strtolower(evo()->getConfig('upload_images', '')));
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        return $extension !== '' && in_array($extension, array_map('trim', $extensions), true);
    }

    /**
     * Store a manager image and return its filename, or null if the destination is unavailable.
     * The two legacy callers retain their own permissions, events and naming rules.
     */
    public static function store(
        string $source,
        string $root,
        string $directory,
        string $name,
        int $permissions,
        int $maxBytes,
        bool $overwrite,
        array $protectedDirectories = []
    ): ?string {
        $root = realpath($root);
        $directory = realpath($directory);
        if ($root === false || $directory === false || !is_dir($directory) || !Path::isBasePath($root, $directory)) {
            return null;
        }
        if ($name === '' || $name === '.' || $name === '..'
            || strpbrk($name, "/\\") !== false || preg_match('/[[:cntrl:]]/', $name)) {
            return null;
        }
        foreach ($protectedDirectories as $protected) {
            $protected = realpath($protected);
            if ($protected !== false && Path::isBasePath($protected, $directory)) {
                return null;
            }
        }

        if (!is_file($source) || !is_readable($source)) {
            return null;
        }
        $extension = strtolower(pathinfo($name, PATHINFO_EXTENSION));
        $types = MimeTypes::getDefault()->getMimeTypes($extension) ?: ['image/*'];
        Validator::make(
            ['bytes' => filesize($source), 'image' => new File($source)],
            ['bytes' => ['integer', 'max:' . $maxBytes], 'image' => ['mimetypes:' . implode(',', $types)]]
        )->validate();

        // Publish a complete file even when two requests choose the same name.
        $temporary = @tempnam($directory, '.evo-upload-');
        if ($temporary === false) {
            return null;
        }
        $reserved = null;
        try {
            if (realpath(dirname($temporary)) !== $directory) {
                return null;
            }
            $disk = Storage::build(['driver' => 'local', 'root' => $directory]);
            if (!$disk->putFileAs('', $source, basename($temporary))) {
                return null;
            }
            if (DIRECTORY_SEPARATOR !== '\\' && !chmod($temporary, $permissions)) {
                return null;
            }
            if (!$overwrite) {
                $stem = pathinfo($name, PATHINFO_FILENAME);
                $extension = substr($name, strlen($stem));
                for ($i = 1; ; $i++) {
                    $target = $directory . DIRECTORY_SEPARATOR . $name;
                    $handle = @fopen($target, 'xb');
                    if ($handle !== false) {
                        fclose($handle);
                        $reserved = $target;
                        break;
                    }
                    if (!file_exists($target) && !is_link($target)) {
                        return null;
                    }
                    $name = $stem . '(' . $i . ')' . $extension;
                }
            }
            if (!$disk->move(basename($temporary), $name)) {
                return null;
            }
            $reserved = null;
            return $name;
        } catch (FilesystemException $e) {
            return null;
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
            if ($reserved !== null) {
                unlink($reserved);
            }
        }
    }
}
