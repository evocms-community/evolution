<?php

namespace EvolutionCMS\Services\CurrentUser;

use EvolutionCMS\Interfaces\CurrentUserSessionInterface;

/**
 * Session adapter for the current user snapshot.
 *
 * The snapshot is stored in a single context scoped key, following the
 * documented $_SESSION['user.context'] format. Legacy flat session keys are
 * intentionally not read or written here.
 *
 * Snapshots must be written through put(), which is the only place where the
 * payload is normalized and filtered. get() returns the stored array as is.
 * A snapshot is considered valid when it holds a non-zero user id; there is
 * no separate authentication flag because the snapshot itself only exists
 * after a successful login.
 *
 * Known users and user_attributes columns are cast to their expected types.
 * Any other key is treated as a TV value and stored as is; only the fields
 * listed in EXCLUDED_FIELDS are dropped.
 */
class SessionStore implements CurrentUserSessionInterface
{
    /**
     * Authentication secrets, session internals and redundant keys that must
     * never reach the snapshot.
     *
     * @var array<int, string>
     */
    protected const EXCLUDED_FIELDS = [
        'password',
        'cachepwd',
        'verified_key',
        'refresh_token',
        'access_token',
        'valid_to',
        'sessionid',
        'internalKey',
        'attributes',
    ];

    /**
     * @param string $context
     * @return bool
     */
    public function has(string $context): bool
    {
        if (!isset($_SESSION) || !is_array($_SESSION)) {
            return false;
        }

        $data = $_SESSION[$this->key($context)] ?? null;

        return is_array($data) && $this->isValid($data);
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

        $data = $_SESSION[$this->key($context)] ?? null;

        if (!is_array($data)) {
            return null;
        }

        if (!$this->isValid($data)) {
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
     * @return bool
     */
    protected function isValid(array $data): bool
    {
        return (int) ($data['id'] ?? 0) > 0;
    }

    /**
     * Normalize the user record to a safe snapshot.
     *
     * Known users and user_attributes columns plus derived values are cast
     * and placed first. All remaining keys are TV values and are copied as
     * is. Authentication secrets, session internals and redundant keys from
     * EXCLUDED_FIELDS are never stored.
     *
     * @param array $data
     * @param string $context
     * @return array
     */
    protected function normalize(array $data, string $context): array
    {
        $permissions = $data['permissions'] ?? [];
        $docgroups = $data['docgroups'] ?? [];

        $snapshot = [
            // users
            'id' => (int) ($data['id'] ?? 0),
            'username' => (string) ($data['username'] ?? ''),

            // user_attributes
            'fullname' => (string) ($data['fullname'] ?? ''),
            'first_name' => (string) ($data['first_name'] ?? ''),
            'middle_name' => (string) ($data['middle_name'] ?? ''),
            'last_name' => (string) ($data['last_name'] ?? ''),
            'role' => (int) ($data['role'] ?? 0),
            'email' => (string) ($data['email'] ?? ''),
            'phone' => (string) ($data['phone'] ?? ''),
            'mobilephone' => (string) ($data['mobilephone'] ?? ''),
            'verified' => (int) ($data['verified'] ?? 0),
            'blocked' => (int) ($data['blocked'] ?? 0),
            'blockeduntil' => (int) ($data['blockeduntil'] ?? 0),
            'blockedafter' => (int) ($data['blockedafter'] ?? 0),
            'logincount' => (int) ($data['logincount'] ?? 0),
            'lastlogin' => (int) ($data['lastlogin'] ?? 0),
            'thislogin' => (int) ($data['thislogin'] ?? 0),
            'failedlogincount' => (int) ($data['failedlogincount'] ?? 0),
            'dob' => (int) ($data['dob'] ?? 0),
            'gender' => (int) ($data['gender'] ?? 0),
            'country' => (string) ($data['country'] ?? ''),
            'street' => (string) ($data['street'] ?? ''),
            'city' => (string) ($data['city'] ?? ''),
            'state' => (string) ($data['state'] ?? ''),
            'zip' => (string) ($data['zip'] ?? ''),
            'fax' => (string) ($data['fax'] ?? ''),
            'photo' => (string) ($data['photo'] ?? ''),
            'comment' => (string) ($data['comment'] ?? ''),
            'createdon' => (int) ($data['createdon'] ?? 0),
            'editedon' => (int) ($data['editedon'] ?? 0),

            // Derived values
            'permissions' => is_array($permissions) ? $permissions : [],
            'docgroups' => is_array($docgroups) ? array_map('intval', $docgroups) : [],
            'token' => (string) ($data['token'] ?? ''),
            'loaded_at' => (int) ($data['loaded_at'] ?? 0),
            'context' => $context,
        ];

        foreach ($data as $key => $value) {
            if (array_key_exists($key, $snapshot)) {
                continue;
            }

            if (in_array((string) $key, self::EXCLUDED_FIELDS, true)) {
                continue;
            }

            $snapshot[$key] = $value;
        }

        return $snapshot;
    }
}
