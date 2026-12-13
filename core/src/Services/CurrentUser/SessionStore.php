<?php

namespace EvolutionCMS\Services\CurrentUser;

use EvolutionCMS\Interfaces\CurrentUserSessionInterface;

/**
 * Session adapter for the current user snapshot.
 *
 * The snapshot is stored in a single context scoped key, following the
 * documented $_SESSION['user.context'] format. Legacy flat session keys are
 * intentionally not read or written here.
 */
class SessionStore implements CurrentUserSessionInterface
{
    /**
     * @param string $context
     * @return array|null
     */
    public function get(string $context): ?array
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return null;
        }

        $data = $_SESSION[$this->key($context)] ?? null;

        if (!is_array($data)) {
            return null;
        }

        $data = $this->normalize($data, $context);

        if (empty($data['validated']) || $data['id'] <= 0) {
            $this->forget($context);

            return null;
        }

        return $data;
    }

    /**
     * @param string $context
     * @param array $data
     * @return void
     */
    public function put(string $context, array $data): void
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            $_SESSION = [];
        }

        $_SESSION[$this->key($context)] = $this->normalize($data, $context);
    }

    /**
     * @param string $context
     * @return void
     */
    public function forget(string $context): void
    {
        unset($_SESSION[$this->key($context)]);
    }

    /**
     * @param string $context
     * @return string
     */
    protected function key(string $context): string
    {
        return 'user.' . $context;
    }

    /**
     * @param array $data
     * @param string $context
     * @return array
     */
    protected function normalize(array $data, string $context): array
    {
        $permissions = $data['permissions'] ?? [];
        $docgroups = $data['docgroups'] ?? [];

        return [
            'id' => (int) ($data['id'] ?? 0),
            'username' => (string) ($data['username'] ?? ''),
            'fullname' => (string) ($data['fullname'] ?? ''),
            'email' => (string) ($data['email'] ?? ''),
            'validated' => (bool) ($data['validated'] ?? false),
            'role' => (int) ($data['role'] ?? 0),
            'permissions' => is_array($permissions) ? $permissions : [],
            'docgroups' => is_array($docgroups) ? array_map('intval', $docgroups) : [],
            'token' => (string) ($data['token'] ?? ''),
            'lastlogin' => (int) ($data['lastlogin'] ?? 0),
            'logincount' => (int) ($data['logincount'] ?? 0),
            'failedlogins' => (int) ($data['failedlogins'] ?? 0),
            'loaded_at' => (int) ($data['loaded_at'] ?? 0),
            'context' => $context,
        ];
    }
}
