<?php

namespace EvolutionCMS\Services\CurrentUser;

use EvolutionCMS\Interfaces\CurrentUserSessionInterface;

/**
 * Session adapter for the current user snapshot.
 *
 * The flat session keys are still the source of truth for the rest of
 * Evolution CMS. The nested snapshot is written as well, but flat keys are
 * kept in sync so legacy code keeps seeing fresh role, permission and
 * document group data.
 */
class SessionStore implements CurrentUserSessionInterface
{
    /**
     * @param string $context
     * @return bool
     */
    public function has(string $context): bool
    {
        return isset($_SESSION) && is_array($_SESSION)
            && !empty($_SESSION[$context . 'Validated']);
    }

    /**
     * @param string $context
     * @return array|null
     */
    public function get(string $context): ?array
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return null;
        }

        $nested = $_SESSION['user'][$context]
            ?? $_SESSION['user.' . $context]
            ?? null;

        if (!$this->has($context)) {
            if (is_array($nested)) {
                $this->forget($context);
            }

            return null;
        }

        $id = (int) ($_SESSION[$context . 'InternalKey'] ?? 0);

        if ($id <= 0) {
            if (is_array($nested)) {
                $this->forget($context);
            }

            return null;
        }

        if (is_array($nested)) {
            $nestedId = (int) ($nested['id'] ?? $nested['InternalKey'] ?? 0);

            if ($nestedId === $id) {
                return $this->normalize($nested, $context);
            }

            // The flat keys are canonical. A snapshot for another user
            // belongs to a previous login and must be discarded.
            $this->forget($context);
        }

        return $this->fromLegacy($context, $id);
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

        $data = $this->normalize($data, $context);

        // Store the snapshot under both supported shapes. The nested array is
        // used by new code, while the dotted key matches the documented
        // $_SESSION['user.context'] format.
        $_SESSION['user'][$context] = $data;
        $_SESSION['user.' . $context] = $data;

        // Transitional dual write to keep legacy session consumers working.
        $_SESSION[$context . 'Shortname'] = $data['username'];
        $_SESSION[$context . 'Fullname'] = $data['fullname'];
        $_SESSION[$context . 'Email'] = $data['email'];
        $_SESSION[$context . 'Validated'] = $data['validated'] ? 1 : 0;
        $_SESSION[$context . 'InternalKey'] = $data['id'];
        $_SESSION[$context . 'Failedlogins'] = $data['failedlogins'];
        $_SESSION[$context . 'Lastlogin'] = $data['lastlogin'];
        $_SESSION[$context . 'Logincount'] = $data['logincount'];
        $_SESSION[$context . 'Role'] = $data['role'];
        $_SESSION[$context . 'Permissions'] = $data['permissions'];
        $_SESSION[$context . 'Docgroups'] = $data['docgroups'];
        $_SESSION[$context . 'Token'] = $data['token'];
    }

    /**
     * @param string $context
     * @return void
     */
    public function forget(string $context): void
    {
        unset($_SESSION['user'][$context], $_SESSION['user.' . $context]);

        if (isset($_SESSION['user']) && is_array($_SESSION['user']) && $_SESSION['user'] === []) {
            unset($_SESSION['user']);
        }
    }

    /**
     * @param string $context
     * @param int $id
     * @return array
     */
    protected function fromLegacy(string $context, int $id): array
    {
        return $this->normalize([
            'id' => $id,
            'username' => $_SESSION[$context . 'Shortname'] ?? '',
            'fullname' => $_SESSION[$context . 'Fullname'] ?? '',
            'email' => $_SESSION[$context . 'Email'] ?? '',
            'validated' => true,
            'role' => $_SESSION[$context . 'Role'] ?? 0,
            'permissions' => $this->readArray($context . 'Permissions'),
            'docgroups' => $this->readArray($context . 'Docgroups'),
            'token' => $_SESSION[$context . 'Token'] ?? '',
            'lastlogin' => $_SESSION[$context . 'Lastlogin'] ?? 0,
            'logincount' => $_SESSION[$context . 'Logincount'] ?? 0,
            'failedlogins' => $_SESSION[$context . 'Failedlogins'] ?? 0,
            'loaded_at' => 0,
        ], $context);
    }

    /**
     * @param array $data
     * @param string $context
     * @return array
     */
    protected function normalize(array $data, string $context): array
    {
        $permissions = $data['permissions'] ?? $data['Permissions'] ?? [];
        $docgroups = $data['docgroups'] ?? $data['Docgroups'] ?? [];

        return [
            'id' => (int) ($data['id'] ?? $data['InternalKey'] ?? 0),
            'username' => (string) ($data['username'] ?? $data['Shortname'] ?? ''),
            'fullname' => (string) ($data['fullname'] ?? $data['Fullname'] ?? ''),
            'email' => (string) ($data['email'] ?? $data['Email'] ?? ''),
            'validated' => (bool) ($data['validated'] ?? $data['Validated'] ?? false),
            'role' => (int) ($data['role'] ?? $data['Role'] ?? 0),
            'permissions' => is_array($permissions) ? $permissions : [],
            'docgroups' => is_array($docgroups) ? array_map('intval', $docgroups) : [],
            'token' => (string) ($data['token'] ?? $data['Token'] ?? ''),
            'lastlogin' => (int) ($data['lastlogin'] ?? $data['Lastlogin'] ?? 0),
            'logincount' => (int) ($data['logincount'] ?? $data['Logincount'] ?? 0),
            'failedlogins' => (int) ($data['failedlogins'] ?? $data['Failedlogins'] ?? 0),
            'loaded_at' => (int) ($data['loaded_at'] ?? $data['loadedAt'] ?? 0),
            'context' => $context,
        ];
    }

    /**
     * @param string $key
     * @return array
     */
    protected function readArray(string $key): array
    {
        $value = $_SESSION[$key] ?? [];

        return is_array($value) ? $value : [];
    }
}
