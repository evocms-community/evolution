<?php

namespace EvolutionCMS\Services;

use EvolutionCMS\Interfaces\CurrentUserActionsInterface;
use EvolutionCMS\Interfaces\CurrentUserRepositoryInterface;
use EvolutionCMS\Interfaces\CurrentUserSessionInterface;
use LogicException;
use Throwable;

/**
 * Read-only access to the current user data for web and manager contexts.
 *
 * The service itself is framework agnostic. Session access, persistence and
 * logout are delegated to adapters, so the service can be reused when the
 * project is split into a Laravel package. Dynamic snapshot keys, such as TV
 * values, are exposed through __get() and all() as they were stored.
 *
 * @property-read int|null $id
 * @property-read string|null $username
 * @property-read string|null $fullname
 * @property-read string|null $first_name
 * @property-read string|null $middle_name
 * @property-read string|null $last_name
 * @property-read string|null $email
 * @property-read string|null $phone
 * @property-read string|null $mobilephone
 * @property-read int $verified
 * @property-read int $blocked
 * @property-read int $blockeduntil
 * @property-read int $blockedafter
 * @property-read int $role
 * @property-read int $logincount
 * @property-read int $lastlogin
 * @property-read int $thislogin
 * @property-read int $failedlogincount
 * @property-read int $dob
 * @property-read int $gender
 * @property-read string|null $country
 * @property-read string|null $street
 * @property-read string|null $city
 * @property-read string|null $state
 * @property-read string|null $zip
 * @property-read string|null $fax
 * @property-read string|null $photo
 * @property-read string|null $comment
 * @property-read int $createdon
 * @property-read int $editedon
 * @property-read array $permissions
 * @property-read array $docgroups
 * @property-read string $token
 * @property-read int $loaded_at
 * @property-read string $context
 */
class CurrentUser
{
    /**
     * @var CurrentUserSessionInterface
     */
    protected $session;

    /**
     * @var CurrentUserRepositoryInterface
     */
    protected $users;

    /**
     * @var CurrentUserActionsInterface
     */
    protected $actions;

    /**
     * @var string
     */
    protected $context;

    /**
     * @var int
     */
    protected $ttl;

    /**
     * @var array<string, array|null>
     */
    protected $data = [];

    /**
     * @var array<string, bool>
     */
    protected $loaded = [];

    /**
     * @var array<string, string>
     */
    protected $aliases = [
        'userId' => 'id',
        'user_id' => 'id',
        'full_name' => 'fullname',
        'last_login' => 'lastlogin',
        'login_count' => 'logincount',
        'failedlogins' => 'failedlogincount',
        'failed_logins' => 'failedlogincount',
        'loadedAt' => 'loaded_at',
    ];

    /**
     * @param CurrentUserSessionInterface $session
     * @param CurrentUserRepositoryInterface $users
     * @param CurrentUserActionsInterface $actions
     * @param string|null $context
     * @param int|null $ttl
     */
    public function __construct(
        CurrentUserSessionInterface $session,
        CurrentUserRepositoryInterface $users,
        CurrentUserActionsInterface $actions,
        ?string $context = null,
        ?int $ttl = null
    ) {
        $this->session = $session;
        $this->users = $users;
        $this->actions = $actions;
        $this->context = $this->normalizeContext($context);
        $this->ttl = $ttl ?? 300;
    }

    /**
     * Read the current user data from the session.
     *
     * @param string|null $context
     * @return $this
     */
    public function load(?string $context = null): self
    {
        $context = $this->contextFor($context);
        $this->context = $context;

        $this->data[$context] = $this->session->get($context);
        $this->loaded[$context] = true;

        if ($this->isSnapshotStale($this->data[$context])) {
            $this->refreshContext($context);
        }

        return $this;
    }

    /**
     * Force a refresh of the current user data from the repository.
     *
     * @param string|null $context
     * @return $this
     */
    public function refresh(?string $context = null): self
    {
        $context = $this->contextFor($context);
        $this->context = $context;

        $this->data[$context] = $this->session->get($context);
        $this->loaded[$context] = true;

        $this->refreshContext($context);

        return $this;
    }

    /**
     * Log out the current user in the given context.
     *
     * @param string|null $context
     * @return void
     */
    public function logout(?string $context = null): void
    {
        $context = $this->contextFor($context);

        $this->actions->logout($context);
        $this->session->forget($context);

        $this->data[$context] = null;
        $this->loaded[$context] = true;
    }

    /**
     * @return bool
     */
    public function isLoggedIn(): bool
    {
        $data = $this->currentData();

        return $data !== null
            && (int) ($data['id'] ?? 0) > 0;
    }

    /**
     * @return bool
     */
    public function isStale(): bool
    {
        return $this->isSnapshotStale($this->currentData());
    }

    /**
     * @return int|null
     */
    public function id(): ?int
    {
        $data = $this->currentData();

        return isset($data['id']) ? (int) $data['id'] : null;
    }

    /**
     * @return string|null
     */
    public function username(): ?string
    {
        $data = $this->currentData();

        return isset($data['username']) ? (string) $data['username'] : null;
    }

    /**
     * @return string
     */
    public function context(): string
    {
        return $this->context;
    }

    /**
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key, $default = null)
    {
        $key = $this->aliases[$key] ?? $key;
        $data = $this->currentData() ?? [];

        return array_key_exists($key, $data) ? $data[$key] : $default;
    }

    /**
     * @param string $key
     * @return bool
     */
    public function has(string $key): bool
    {
        $key = $this->aliases[$key] ?? $key;

        return array_key_exists($key, $this->currentData() ?? []);
    }

    /**
     * @return array
     */
    public function all(): array
    {
        return $this->currentData() ?? [];
    }

    /**
     * @return array
     */
    public function toArray(): array
    {
        return $this->all();
    }

    /**
     * @param string $permission
     * @return bool
     */
    public function hasPermission(string $permission): bool
    {
        if (!$this->isLoggedIn()) {
            return false;
        }

        $data = $this->currentData() ?? [];

        if ((int) ($data['role'] ?? 0) === 1) {
            return true;
        }

        $permissions = $data['permissions'] ?? [];

        return isset($permissions[$permission]) && (bool) $permissions[$permission];
    }

    /**
     * @param string $name
     * @return mixed
     */
    public function __get(string $name)
    {
        return $this->get($name);
    }

    /**
     * @param string $name
     * @return bool
     */
    public function __isset(string $name): bool
    {
        return $this->has($name);
    }

    /**
     * @param string $name
     * @param mixed $value
     * @return void
     */
    public function __set(string $name, $value): void
    {
        throw new LogicException(sprintf(
            'Current user context is read-only, cannot set "%s".',
            $name
        ));
    }

    /**
     * @param string $name
     * @return void
     */
    public function __unset(string $name): void
    {
        throw new LogicException(sprintf(
            'Current user context is read-only, cannot unset "%s".',
            $name
        ));
    }

    /**
     * @return array|null
     */
    protected function currentData(): ?array
    {
        $this->ensureLoaded();

        return $this->data[$this->context] ?? null;
    }

    /**
     * @return void
     */
    protected function ensureLoaded(): void
    {
        if (empty($this->loaded[$this->context])) {
            $this->load($this->context);
        }
    }

    /**
     * @param string $context
     * @return void
     */
    protected function refreshContext(string $context): void
    {
        $current = $this->data[$context] ?? null;
        $id = (int) ($current['id'] ?? 0);

        if ($id <= 0) {
            $this->session->forget($context);
            $this->data[$context] = null;

            return;
        }

        try {
            $snapshot = $this->users->find($id, $context, $current['token'] ?? null);
        } catch (Throwable $exception) {
            // Keep the existing snapshot when the data source is unavailable.
            return;
        }

        if ($snapshot === null) {
            $this->session->forget($context);
            $this->data[$context] = null;

            return;
        }

        $this->session->put($context, $snapshot);
        $this->data[$context] = $this->session->get($context) ?? $snapshot;
    }

    /**
     * @param array|null $data
     * @return bool
     */
    protected function isSnapshotStale(?array $data): bool
    {
        if ($data === null || (int) ($data['id'] ?? 0) <= 0) {
            return false;
        }

        if ($this->ttl < 0) {
            return false;
        }

        $loadedAt = (int) ($data['loaded_at'] ?? 0);

        return $loadedAt <= 0 || (time() - $loadedAt) >= $this->ttl;
    }

    /**
     * @param string|null $context
     * @return string
     */
    protected function contextFor(?string $context): string
    {
        if ($context !== null && $context !== '') {
            return $this->normalizeContext($context);
        }

        if ($this->context !== '') {
            return $this->context;
        }

        return $this->normalizeContext(null);
    }

    /**
     * @param string|null $context
     * @return string
     */
    protected function normalizeContext(?string $context): string
    {
        if ($context === 'mgr' || $context === 'manager') {
            return 'mgr';
        }

        if (is_string($context) && $context !== '') {
            return 'web';
        }

        return defined('IN_MANAGER_MODE') && IN_MANAGER_MODE === true ? 'mgr' : 'web';
    }
}
