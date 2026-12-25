<?php

namespace EvolutionCMS\Console\Packages;

use EvolutionCMS\Models\SiteTemplate;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

class PackageCreateCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'package:create {packagename? : Package name in vendor/packagename format} {--i|interactive : Ask for missing values interactively} {--parse-templates : Generate controllers and views from site templates} {--update-config : Add ControllerNamespace setting to custom config} {--author= : Author name, optionally "Name <email>"} {--email= : Author email}';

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

            if (File::exists($packageDir)) {
                throw new RuntimeException('Package directory already exists: ' . $packageDir);
            }

            $customComposer = $this->prepareCustomComposer($composerPath, $package['name'], $packageDir);
            $composerExisted = File::isFile($composerPath);
            $originalComposer = $composerExisted ? File::get($composerPath) : null;

            $templateFiles = [
                'controllers' => [],
                'views' => [],
                'alias_updates' => [],
            ];
            $templatesParsed = $this->shouldParseTemplates();

            if ($templatesParsed) {
                $templateFiles = $this->prepareTemplateFiles($this->loadTemplates(), $package);
            }

            $controllersCreated = !empty($templateFiles['controllers']);
            $controllerNamespace = $package['namespace'] . '\\Controllers\\';
            $configPath = $corePath . DIRECTORY_SEPARATOR . 'custom' . DIRECTORY_SEPARATOR . 'config'
                . DIRECTORY_SEPARATOR . 'cms' . DIRECTORY_SEPARATOR . 'settings'
                . DIRECTORY_SEPARATOR . 'ControllerNamespace.php';
            $configExists = File::exists($configPath);
            $updateConfig = $this->shouldUpdateConfig($templatesParsed, $controllersCreated);
            $writeConfig = $updateConfig && !$configExists;

            $packageDirCreated = false;
            $composerWritten = false;
            $configCreated = false;
            try {
                $this->createPackage($packageDir, $package, $author, $templateFiles);
                $packageDirCreated = true;
                $this->writeCustomComposer($composerPath, $customComposer);
                $composerWritten = true;

                if ($writeConfig) {
                    $this->writeControllerNamespaceConfig($configPath, $controllerNamespace);
                    $configCreated = true;
                }

                $this->updateTemplateAliases($templateFiles['alias_updates']);
            } catch (Throwable $e) {
                if ($configCreated) {
                    try {
                        File::delete($configPath);
                    } catch (Throwable $rollbackError) {
                    }
                }

                if ($packageDirCreated || File::isDirectory($packageDir)) {
                    File::deleteDirectory($packageDir);
                }

                if ($composerWritten) {
                    try {
                        if ($composerExisted && $originalComposer !== null) {
                            File::put($composerPath, $originalComposer, true);
                        } else {
                            File::delete($composerPath);
                        }
                    } catch (Throwable $rollbackError) {
                    }
                }

                throw $e;
            }

            $this->info('Package ' . $package['name'] . ' created at ' . $packageDir);
            $this->info('Updated ' . $composerPath);

            if (!empty($templateFiles['controllers']) || !empty($templateFiles['views'])) {
                $this->info(
                    'Generated ' . count($templateFiles['controllers']) . ' controller(s) and '
                    . count($templateFiles['views']) . ' view(s) from templates.'
                );
            }

            if (!empty($templateFiles['alias_updates'])) {
                $this->info('Updated ' . count($templateFiles['alias_updates']) . ' template alias(es).');
            }

            if ($templatesParsed) {
                if (!$controllersCreated) {
                    $this->warn(
                        'Warning: no template controllers were generated; ControllerNamespace configuration was not changed.'
                    );
                    $this->line($this->controllerNamespaceMessage($controllerNamespace));
                } elseif ($updateConfig) {
                    if ($configExists) {
                        $this->warn(
                            'Warning: ' . $configPath . ' already exists and was not overwritten.'
                        );
                        $this->line($this->controllerNamespaceMessage($controllerNamespace));
                    } else {
                        $this->info('Created ' . $configPath);
                    }
                } else {
                    $this->line($this->controllerNamespaceMessage($controllerNamespace));
                }
            }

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
        return (bool)$this->option('interactive');
    }

    /**
     * Decide whether site templates should be parsed.
     *
     * @return bool
     */
    private function shouldParseTemplates(): bool
    {
        if ((bool)$this->option('parse-templates')) {
            return true;
        }

        if ($this->isInteractiveMode()) {
            return (bool)$this->confirm('Generate controllers and views from site templates?', false);
        }

        return false;
    }

    /**
     * Decide whether the ControllerNamespace setting should be added.
     *
     * @param bool $templatesParsed
     * @param bool $controllersCreated
     * @return bool
     */
    private function shouldUpdateConfig(bool $templatesParsed, bool $controllersCreated): bool
    {
        if (!$templatesParsed || !$controllersCreated) {
            return false;
        }

        if ((bool)$this->option('update-config')) {
            return true;
        }

        if ($this->isInteractiveMode()) {
            return (bool)$this->confirm('Add ControllerNamespace setting to custom config?', false);
        }

        return false;
    }

    /**
     * Build the message telling the user which ControllerNamespace to set.
     *
     * @param string $namespace
     * @return string
     */
    private function controllerNamespaceMessage(string $namespace): string
    {
        return 'Set the "Controller Namespace" (ControllerNamespace) setting to: ' . $namespace;
    }

    /**
     * Write the ControllerNamespace custom configuration file.
     *
     * @param string $path
     * @param string $namespace
     * @return void
     */
    private function writeControllerNamespaceConfig(string $path, string $namespace): void
    {
        File::ensureDirectoryExists(dirname($path));

        $escapedNamespace = str_replace('\\', '\\\\', $namespace);
        $contents = "<?php\n\nreturn \"" . $escapedNamespace . "\";\n";

        if (File::put($path, $contents, true) === false) {
            throw new RuntimeException('Unable to write file: ' . $path);
        }
    }

    /**
     * Load site templates from the database.
     *
     * @return array
     */
    private function loadTemplates(): array
    {
        try {
            return SiteTemplate::query()
                ->orderBy('id')
                ->get(['id', 'templatecontroller', 'templatealias'])
                ->all();
        } catch (Throwable $e) {
            throw new RuntimeException('Unable to load site templates: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * Prepare template controllers, views and alias updates.
     *
     * @param array $templates
     * @param array $package
     * @return array
     */
    private function prepareTemplateFiles(array $templates, array $package): array
    {
        $controllers = [];
        $views = [];
        $aliasUpdates = [];
        $prefix = $package['folder'] . '::';

        foreach ($templates as $template) {
            $controller = trim((string)$template->templatecontroller);

            if ($controller === '') {
                continue;
            }

            if (!$this->isValidControllerName($controller)) {
                $this->warn(
                    'Warning: ignoring template #' . $template->id . ' with invalid templatecontroller "'
                    . $template->templatecontroller . '".'
                );

                continue;
            }

            if (strtolower($controller) === 'base') {
                $this->warn(
                    'Warning: ignoring template #' . $template->id
                    . ' with templatecontroller "Base" because it conflicts with the generated Base controller.'
                );

                continue;
            }

            $controllerKey = strtolower($controller);

            if (isset($controllers[$controllerKey]) && $controllers[$controllerKey] !== $controller) {
                $this->warn(
                    'Warning: ignoring template #' . $template->id . ' with conflicting templatecontroller "'
                    . $template->templatecontroller . '".'
                );

                continue;
            }

            $controllers[$controllerKey] = $controller;

            $alias = trim((string)$template->templatealias);

            if ($alias === '') {
                continue;
            }

            $needsAliasUpdate = true;

            if (strpos($alias, '::') !== false) {
                if (strpos($alias, $prefix) === 0) {
                    $alias = substr($alias, strlen($prefix));
                    $needsAliasUpdate = false;
                } else {
                    $this->warn(
                        'Warning: ignoring invalid templatealias "' . $template->templatealias
                        . '" for template #' . $template->id . '.'
                    );

                    continue;
                }
            }

            if (!$this->isValidViewAlias($alias)) {
                $this->warn(
                    'Warning: ignoring invalid templatealias "' . $template->templatealias
                    . '" for template #' . $template->id . '.'
                );

                continue;
            }

            if (strtolower($alias) === 'layout') {
                $this->warn(
                    'Warning: ignoring templatealias "' . $template->templatealias
                    . '" for template #' . $template->id . ' because it conflicts with layout.blade.php.'
                );

                continue;
            }

            $views[$alias] = true;

            if ($needsAliasUpdate) {
                $aliasUpdates[] = [
                    'id' => $template->id,
                    'alias' => $prefix . $alias,
                ];
            }
        }

        return [
            'controllers' => array_values($controllers),
            'views' => array_keys($views),
            'alias_updates' => $aliasUpdates,
        ];
    }

    /**
     * Check whether a template controller name is valid.
     *
     * @param string $name
     * @return bool
     */
    private function isValidControllerName(string $name): bool
    {
        if (!preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
            return false;
        }

        $keywords = [
            'abstract', 'and', 'array', 'as', 'break', 'callable', 'case', 'catch', 'class', 'clone',
            'const', 'continue', 'declare', 'default', 'die', 'do', 'echo', 'else', 'elseif', 'empty',
            'enddeclare', 'endfor', 'endforeach', 'endif', 'endswitch', 'endwhile', 'eval', 'exit',
            'extends', 'final', 'finally', 'fn', 'for', 'foreach', 'function', 'global', 'goto', 'if',
            'implements', 'include', 'include_once', 'instanceof', 'insteadof', 'interface', 'isset',
            'list', 'match', 'namespace', 'new', 'or', 'print', 'private', 'protected', 'public',
            'readonly', 'require', 'require_once', 'return', 'static', 'switch', 'throw', 'trait',
            'try', 'unset', 'use', 'var', 'while', 'xor', 'yield',
        ];

        return !in_array(strtolower($name), $keywords, true);
    }

    /**
     * Check whether a template alias is a safe view name.
     *
     * @param string $alias
     * @return bool
     */
    private function isValidViewAlias(string $alias): bool
    {
        return (bool)preg_match('/^[A-Za-z0-9_-]+(\.[A-Za-z0-9_-]+)*$/', $alias);
    }

    /**
     * Update template aliases in the database.
     *
     * @param array $updates
     * @return void
     */
    private function updateTemplateAliases(array $updates): void
    {
        if (empty($updates)) {
            return;
        }

        try {
            $connection = (new SiteTemplate())->getConnection();
            $connection->transaction(function () use ($updates) {
                foreach ($updates as $update) {
                    SiteTemplate::query()
                        ->whereKey($update['id'])
                        ->update(['templatealias' => $update['alias']]);
                }
            });
        } catch (Throwable $e) {
            throw new RuntimeException('Unable to update site templates: ' . $e->getMessage(), 0, $e);
        }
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
     * @param array $templateFiles
     * @return void
     */
    private function createPackage(string $packageDir, array $package, array $author, array $templateFiles = []): void
    {
        File::ensureDirectoryExists($packageDir);

        foreach (['src', 'plugins', 'snippets', 'views'] as $subdirectory) {
            File::ensureDirectoryExists($packageDir . DIRECTORY_SEPARATOR . $subdirectory);
        }

        $controllersDir = $packageDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . 'Controllers';
        File::ensureDirectoryExists($controllersDir);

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

        if (File::put(
            $packageDir . DIRECTORY_SEPARATOR . 'composer.json',
            json_encode($composer, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n",
            true
        ) === false) {
            throw new RuntimeException('Unable to write file: ' . $packageDir . DIRECTORY_SEPARATOR . 'composer.json');
        }

        if (File::put(
            $packageDir . DIRECTORY_SEPARATOR . 'routes.php',
            <<<'PHP'
<?php

use Illuminate\Support\Facades\Route;

// Define package routes here.
PHP
            . "\n",
            true
        ) === false) {
            throw new RuntimeException('Unable to write file: ' . $packageDir . DIRECTORY_SEPARATOR . 'routes.php');
        }

        $provider = <<<'PHP'
<?php

namespace {{namespace}};

use EvolutionCMS\ServiceProvider;

class {{provider}} extends ServiceProvider
{
    public function register()
    {
    }

    public function boot()
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes.php');
        $this->loadViewsFrom(__DIR__ . '/../views', '{{package}}');
        $this->loadPluginsFrom(__DIR__ . '/../plugins/');
        $this->loadSnippetsFrom(__DIR__ . '/../snippets/');
    }
}
PHP;

        $provider = strtr($provider, [
            '{{namespace}}' => $package['namespace'],
            '{{provider}}' => $package['provider'],
            '{{package}}' => $package['folder'],
        ]);

        $providerPath = $packageDir . DIRECTORY_SEPARATOR . 'src' . DIRECTORY_SEPARATOR . $package['provider'] . '.php';

        if (File::put($providerPath, $provider . "\n", true) === false) {
            throw new RuntimeException('Unable to write file: ' . $providerPath);
        }

        $controller = <<<'PHP'
<?php

namespace {{namespace}}\Controllers;

use EvolutionCMS\TemplateController;

class Base extends TemplateController
{
    public function process()
    {
        //$this->content = evo()->rewriteUrls($this->content);
    }
}
PHP;

        $controller = strtr($controller, [
            '{{namespace}}' => $package['namespace'],
        ]);

        $controllerPath = $controllersDir . DIRECTORY_SEPARATOR . 'Base.php';

        if (File::put($controllerPath, $controller . "\n", true) === false) {
            throw new RuntimeException('Unable to write file: ' . $controllerPath);
        }

        $layoutPath = $packageDir . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . 'layout.blade.php';

        if (File::put($layoutPath, '', true) === false) {
            throw new RuntimeException('Unable to write file: ' . $layoutPath);
        }

        foreach ($templateFiles['controllers'] ?? [] as $controllerName) {
            $templateController = <<<'PHP'
<?php

namespace {{namespace}}\Controllers;

class {{controller}} extends Base
{
    public function process()
    {
        parent::process();
    }
}
PHP;

            $templateController = strtr($templateController, [
                '{{namespace}}' => $package['namespace'],
                '{{controller}}' => $controllerName,
            ]);

            $templateControllerPath = $controllersDir . DIRECTORY_SEPARATOR . $controllerName . '.php';

            if (File::put($templateControllerPath, $templateController . "\n", true) === false) {
                throw new RuntimeException('Unable to write file: ' . $templateControllerPath);
            }
        }

        foreach ($templateFiles['views'] ?? [] as $viewAlias) {
            $viewRelativePath = str_replace('.', DIRECTORY_SEPARATOR, $viewAlias) . '.blade.php';
            $viewPath = $packageDir . DIRECTORY_SEPARATOR . 'views' . DIRECTORY_SEPARATOR . $viewRelativePath;

            File::ensureDirectoryExists(dirname($viewPath));

            if (File::put($viewPath, "@extends('" . $package['folder'] . "::layout')\n", true) === false) {
                throw new RuntimeException('Unable to write file: ' . $viewPath);
            }
        }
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
        if (File::isFile($composerPath)) {
            $contents = File::get($composerPath);
            $data = json_decode($contents, true);

            if (json_last_error() !== JSON_ERROR_NONE || !is_array($data)) {
                throw new RuntimeException('Invalid JSON in ' . $composerPath . ': ' . json_last_error_msg());
            }
        } elseif (File::exists($composerPath)) {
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
     * Write the custom composer.json file.
     *
     * @param string $path
     * @param string $contents
     * @return void
     */
    private function writeCustomComposer(string $path, string $contents): void
    {
        File::ensureDirectoryExists(dirname($path));

        if (File::put($path, $contents, true) === false) {
            throw new RuntimeException('Unable to write file: ' . $path);
        }
    }
}
