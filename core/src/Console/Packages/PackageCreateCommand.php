<?php

namespace EvolutionCMS\Console\Packages;

use FilesystemIterator;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class PackageCreateCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'package:create {packagename? : Package name in vendor/packagename format} {--i|interactive : Ask for missing values interactively} {--author= : Author name, optionally "Name <email>"} {--email= : Author email}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Create a custom package skeleton';

    /**
     * Composer package name pattern.
     */
    private const PACKAGE_NAME_PATTERN = '/^[a-z0-9]([_.-]?[a-z0-9]+)*\/[a-z0-9](([_.]|-{1,2})?[a-z0-9]+)*$/';

    /**
     * Execute the console command.
     *
     * @return int
     */
    public function handle()
    {
        try {
            $package = $this->resolvePackageName();
            $author = $this->resolveAuthor();

            $basePath = $this->getBasePath();
            $corePath = $this->getCorePath();
            $packageDir = $basePath . DIRECTORY_SEPARATOR . $package['folder'];
            $composerPath = $corePath . DIRECTORY_SEPARATOR . 'custom' . DIRECTORY_SEPARATOR . 'composer.json';

            if (file_exists($packageDir) || is_link($packageDir)) {
                throw new RuntimeException('Package directory already exists: ' . $packageDir);
            }

            $customComposer = $this->prepareCustomComposer($composerPath, $package['name'], $packageDir);

            $packageDirCreated = false;
            try {
                $this->createPackage($packageDir, $package, $author);
                $packageDirCreated = true;
                $this->writeCustomComposer($composerPath, $customComposer);
            } catch (Throwable $e) {
                if ($packageDirCreated || is_dir($packageDir)) {
                    $this->deleteDirectory($packageDir);
                }

                throw $e;
            }

            $this->info('Package ' . $package['name'] . ' created at ' . $packageDir);
            $this->info('Updated ' . $composerPath);
            $this->line('Next: composer --working-dir=core update ' . $package['name']);

            return 0;
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return 1;
        }
    }

    /**
     * Resolve the package name from the argument or interactive input.
     *
     * @return array
     */
    private function resolvePackageName(): array
    {
        $argument = $this->argument('packagename');

        if (is_string($argument) && trim($argument) !== '') {
            return $this->parsePackageName($argument);
        }

        if (!$this->isInteractiveMode()) {
            throw new RuntimeException('Package name is required. Pass it as an argument or run with --interactive (-i).');
        }

        while (true) {
            $answer = $this->ask('Package name (vendor/packagename)');

            if ($answer === null) {
                throw new RuntimeException('Package name is required.');
            }

            if (trim((string)$answer) === '') {
                $this->error('Package name is required.');

                continue;
            }

            try {
                return $this->parsePackageName((string)$answer);
            } catch (RuntimeException $e) {
                $this->error($e->getMessage());
            }
        }
    }

    /**
     * Parse and validate a Composer package name.
     *
     * @param string $value
     * @return array
     */
    private function parsePackageName(string $value): array
    {
        $name = strtolower(trim($value));

        if (!preg_match(self::PACKAGE_NAME_PATTERN, $name)) {
            throw new RuntimeException('Invalid package name. Use the vendor/packagename format with lowercase letters, digits, dots, underscores, or hyphens.');
        }

        [$vendor, $package] = explode('/', $name, 2);

        $vendorNamespace = $this->studly($vendor);
        $packageNamespace = $this->studly($package);
        $namespace = $vendorNamespace . '\\' . $packageNamespace;
        $provider = $packageNamespace . 'ServiceProvider';

        return [
            'name' => $name,
            'folder' => $package,
            'namespace' => $namespace,
            'provider' => $provider,
            'provider_fqcn' => $namespace . '\\' . $provider,
            'view_namespace' => str_replace('/', '-', $name),
        ];
    }

    /**
     * Convert a package name segment to a valid StudlyCase PHP identifier.
     *
     * @param string $value
     * @return string
     */
    private function studly(string $value): string
    {
        $value = preg_replace('/[^a-zA-Z0-9]+/', ' ', $value);
        $parts = preg_split('/\s+/', trim((string)$value));
        $result = implode('', array_map('ucfirst', $parts));

        if (!preg_match('/^[A-Za-z_]/', $result)) {
            $result = 'Package' . $result;
        }

        return $result;
    }

    /**
     * Resolve the package author from options or interactive input.
     *
     * @return array
     */
    private function resolveAuthor(): array
    {
        $author = $this->option('author');
        $email = $this->option('email');

        if (!is_string($author) || trim($author) === '') {
            if (!$this->isInteractiveMode()) {
                throw new RuntimeException('Author is required. Use --author or run with --interactive (-i).');
            }

            while (true) {
                $answer = $this->ask('Author name');

                if ($answer === null) {
                    throw new RuntimeException('Author is required.');
                }

                if (trim((string)$answer) === '') {
                    $this->error('Author name is required.');

                    continue;
                }

                $author = (string)$answer;

                break;
            }

            if (!is_string($email) || trim($email) === '') {
                $answer = $this->ask('Author email (optional)');

                if (is_string($answer) && trim($answer) !== '') {
                    $email = $answer;
                }
            }
        }

        return $this->parseAuthor((string)$author, is_string($email) ? $email : null);
    }

    /**
     * Parse and validate the author data.
     *
     * @param string $author
     * @param string|null $email
     * @return array
     */
    private function parseAuthor(string $author, ?string $email): array
    {
        $name = trim($author);
        $email = $email === null ? null : trim($email);

        if (preg_match('/^(.*?)\s*<([^<>]+)>\s*$/s', $name, $matches)) {
            $name = trim($matches[1]);

            if ($email === null || $email === '') {
                $email = trim($matches[2]);
            }
        }

        if ($name === '') {
            throw new RuntimeException('Author name cannot be empty.');
        }

        $data = ['name' => $name];

        if ($email !== null && $email !== '') {
            if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
                throw new RuntimeException('Invalid author email: ' . $email);
            }

            $data['email'] = $email;
        }

        return $data;
    }

    /**
     * Check whether interactive mode was explicitly enabled.
     *
     * @return bool
     */
    private function isInteractiveMode(): bool
    {
        return (bool)$this->option('interactive') && $this->input->isInteractive();
    }

    /**
     * Get the project root path.
     *
     * @return string
     */
    private function getBasePath(): string
    {
        if (defined('MODX_BASE_PATH')) {
            return rtrim(MODX_BASE_PATH, '/\\');
        }

        if (defined('EVO_CORE_PATH')) {
            return dirname(rtrim(EVO_CORE_PATH, '/\\'));
        }

        return dirname(__DIR__, 4);
    }

    /**
     * Get the core path.
     *
     * @return string
     */
    private function getCorePath(): string
    {
        if (defined('EVO_CORE_PATH')) {
            return rtrim(EVO_CORE_PATH, '/\\');
        }

        return dirname(__DIR__, 3);
    }

    /**
     * Create the package directory and files.
     *
     * @param string $packageDir
     * @param array $package
     * @param array $author
     * @return void
     */
    private function createPackage(string $packageDir, array $package, array $author): void
    {
        $this->makeDirectory($packageDir);

        foreach (['src', 'plugins', 'snippets', 'views'] as $subdirectory) {
            $this->makeDirectory($packageDir . DIRECTORY_SEPARATOR . $subdirectory);
        }

        $composer = [
            'name' => $package['name'],
            'type' => 'library',
            'authors' => [$author],
            'autoload' => [
                'psr-4' => [
                    $package['namespace'] . '\\' => 'src/',
                ],
            ],
            'extra' => [
                'laravel' => [
                    'providers' => [
                        $package['provider_fqcn'],
                    ],
                ],
            ],
        ];

        $this->writeFile(
            $packageDir . DIRECTORY_SEPARATOR . 'composer.json',
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
        );

        $this->writeFile(
            $packageDir . DIRECTORY_SEPARATOR . 'routes.php',
            <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

// Define package routes here.
PHP
            . "\n"
        );

        $provider = <<<'PHP'
<?php

namespace {{namespace}};

use Illuminate\Support\ServiceProvider;

class {{provider}} extends ServiceProvider
{
    public function register()
    {
    }

    public function boot()
    {
        $this->loadRoutesFrom(dirname(__DIR__) . '/routes.php');
        $this->loadViewsFrom(dirname(__DIR__) . '/views', '{{viewNamespace}}');
    }
}
PHP;

        $provider = strtr($provider, [
            '{{namespace}}' => $package['namespace'],
            '{{provider}}' => $package['provider'],
            '{{viewNamespace}}' => $package['view_namespace'],
        ]);

        $this->writeFile(
            $packageDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $package['provider'] . '.php',
            $provider . "\n"
        );
    }

    /**
     * Prepare the updated custom composer.json contents.
     *
     * @param string $composerPath
     * @param string $packageName
     * @param string $packageDir
     * @return string
     */
    private function prepareCustomComposer(string $composerPath, string $packageName, string $packageDir): string
    {
        if (is_file($composerPath)) {
            $contents = @file_get_contents($composerPath);

            if ($contents === false) {
                throw new RuntimeException('Unable to read ' . $composerPath);
            }

            $data = json_decode($contents, true);

            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                throw new RuntimeException('Invalid JSON in ' . $composerPath . ': ' . json_last_error_msg());
            }
        } elseif (file_exists($composerPath)) {
            throw new RuntimeException('Composer path is not a file: ' . $composerPath);
        } else {
            $data = [
                'name' => 'evolutioncms/custom',
                'require' => [],
                'repositories' => [],
            ];
        }

        if (!isset($data['require'])) {
            $data['require'] = [];
        }

        if (!is_array($data['require'])) {
            throw new RuntimeException('Invalid "require" section in ' . $composerPath);
        }

        $data['require'][$packageName] = '*@dev';

        if (!isset($data['repositories'])) {
            $data['repositories'] = [];
        }

        if (!is_array($data['repositories'])) {
            throw new RuntimeException('Invalid "repositories" section in ' . $composerPath);
        }

        $customDir = dirname($composerPath);
        $relativeUrl = $this->relativePath($customDir, $packageDir);
        $repository = [
            'type' => 'path',
            'url' => $relativeUrl,
        ];

        $found = false;
        foreach ($data['repositories'] as $existing) {
            if (is_array($existing) && $this->repositoryPointsTo($existing, $customDir, $packageDir)) {
                $found = true;

                break;
            }
        }

        if (!$found) {
            if (array_is_list($data['repositories'])) {
                $data['repositories'][] = $repository;
            } else {
                $key = $packageName;
                $suffix = 2;

                while (array_key_exists($key, $data['repositories'])) {
                    $key = $packageName . '-' . $suffix++;
                }

                $data['repositories'][$key] = $repository;
            }
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);

        if ($json === false) {
            throw new RuntimeException('Unable to encode ' . $composerPath . ': ' . json_last_error_msg());
        }

        return $json . "\n";
    }

    /**
     * Check whether a repository entry points to the package directory.
     *
     * @param array $repository
     * @param string $composerDir
     * @param string $packageDir
     * @return bool
     */
    private function repositoryPointsTo(array $repository, string $composerDir, string $packageDir): bool
    {
        if (($repository['type'] ?? null) !== 'path' || !isset($repository['url']) || !is_string($repository['url'])) {
            return false;
        }

        $url = str_replace('\\', '/', $repository['url']);
        $url = $this->isAbsolutePath($url) ? $url : $composerDir . '/' . $url;

        return $this->canonicalPath($url) === $this->canonicalPath($packageDir);
    }

    /**
     * Build a relative path from one directory to a target path.
     *
     * @param string $fromDir
     * @param string $toPath
     * @return string
     */
    private function relativePath(string $fromDir, string $toPath): string
    {
        [$fromRoot, $fromParts] = $this->splitPath($this->canonicalPath($fromDir));
        [$toRoot, $toParts] = $this->splitPath($this->canonicalPath($toPath));

        if ($fromRoot !== $toRoot) {
            throw new RuntimeException('Unable to build a relative path from ' . $fromDir . ' to ' . $toPath);
        }

        $common = 0;
        $max = min(count($fromParts), count($toParts));

        while ($common < $max && $fromParts[$common] === $toParts[$common]) {
            $common++;
        }

        $parts = array_fill(0, count($fromParts) - $common, '..');
        $parts = array_merge($parts, array_slice($toParts, $common));

        return $parts === [] ? '.' : implode('/', $parts);
    }

    /**
     * Normalize a path without accessing the filesystem.
     *
     * @param string $path
     * @return string
     */
    private function canonicalPath(string $path): string
    {
        [$root, $parts] = $this->splitPath(str_replace('\\', '/', $path));
        $normalized = [];

        foreach ($parts as $part) {
            if ($part === '' || $part === '.') {
                continue;
            }

            if ($part === '..') {
                if ($normalized !== [] && end($normalized) !== '..') {
                    array_pop($normalized);
                } elseif ($root === '') {
                    $normalized[] = '..';
                }

                continue;
            }

            $normalized[] = $part;
        }

        if ($root === '/') {
            return '/' . implode('/', $normalized);
        }

        if ($root !== '') {
            return $root . '/' . implode('/', $normalized);
        }

        return $normalized === [] ? '.' : implode('/', $normalized);
    }

    /**
     * Split a path into its root and segments.
     *
     * @param string $path
     * @return array
     */
    private function splitPath(string $path): array
    {
        if (preg_match('/^([A-Za-z]:)(?:\/(.*))?$/', $path, $matches)) {
            $rest = isset($matches[2]) && $matches[2] !== '' ? explode('/', $matches[2]) : [];

            return [$matches[1], $rest];
        }

        if (str_starts_with($path, '/')) {
            $rest = trim($path, '/');

            return ['/', $rest === '' ? [] : explode('/', $rest)];
        }

        if ($path === '.' || $path === '') {
            return ['', []];
        }

        return ['', explode('/', $path)];
    }

    /**
     * Check whether a path is absolute.
     *
     * @param string $path
     * @return bool
     */
    private function isAbsolutePath(string $path): bool
    {
        return str_starts_with($path, '/') || preg_match('/^[A-Za-z]:\//', $path) === 1;
    }

    /**
     * Create a directory recursively.
     *
     * @param string $path
     * @return void
     */
    private function makeDirectory(string $path): void
    {
        if (is_dir($path)) {
            return;
        }

        if (!@mkdir($path, 0755, true) && !is_dir($path)) {
            throw new RuntimeException('Unable to create directory: ' . $path);
        }
    }

    /**
     * Write a package file.
     *
     * @param string $path
     * @param string $contents
     * @return void
     */
    private function writeFile(string $path, string $contents): void
    {
        if (file_put_contents($path, $contents, LOCK_EX) === false) {
            throw new RuntimeException('Unable to write file: ' . $path);
        }
    }

    /**
     * Write the custom composer.json file atomically.
     *
     * @param string $path
     * @param string $contents
     * @return void
     */
    private function writeCustomComposer(string $path, string $contents): void
    {
        $directory = dirname($path);
        $this->makeDirectory($directory);

        $tempPath = null;
        $handle = false;

        for ($attempt = 0; $attempt < 10; $attempt++) {
            $candidate = $directory . DIRECTORY_SEPARATOR . '.composer-' . bin2hex(random_bytes(8)) . '.tmp';
            $handle = @fopen($candidate, 'x');

            if ($handle !== false) {
                $tempPath = $candidate;

                break;
            }
        }

        if ($tempPath === null) {
            throw new RuntimeException('Unable to create a temporary file for ' . $path);
        }

        try {
            $length = strlen($contents);
            $written = 0;

            while ($written < $length) {
                $bytes = @fwrite($handle, substr($contents, $written));

                if ($bytes === false || $bytes === 0) {
                    throw new RuntimeException('Unable to write temporary file: ' . $tempPath);
                }

                $written += $bytes;
            }

            fclose($handle);
            $handle = false;

            $mode = is_file($path) ? (fileperms($path) & 0777) : 0644;
            @chmod($tempPath, $mode);

            if (!@rename($tempPath, $path)) {
                throw new RuntimeException('Unable to replace ' . $path);
            }
        } catch (Throwable $e) {
            if (is_resource($handle)) {
                fclose($handle);
            }

            @unlink($tempPath);

            throw $e;
        }
    }

    /**
     * Recursively delete a directory.
     *
     * @param string $directory
     * @return void
     */
    private function deleteDirectory(string $directory): void
    {
        if (!is_dir($directory) || is_link($directory)) {
            return;
        }

        $items = new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS);

        foreach ($items as $item) {
            if ($item->isDir() && !$item->isLink()) {
                $this->deleteDirectory($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }

        @rmdir($directory);
    }
}
