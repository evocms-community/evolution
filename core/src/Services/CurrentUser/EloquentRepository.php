<?php

namespace EvolutionCMS\Services\CurrentUser;

use EvolutionCMS\Interfaces\CurrentUserRepositoryInterface;
use EvolutionCMS\Models\MemberGroup;
use EvolutionCMS\Models\RolePermissions;
use EvolutionCMS\Models\User;
use EvolutionCMS\Models\UserRole;

/**
 * Eloquent backed snapshot builder.
 *
 * Mirrors the data written by the user manager on login so that a refreshed
 * snapshot and a fresh login cannot drift apart.
 */
class EloquentRepository implements CurrentUserRepositoryInterface
{
    /**
     * @param int $id
     * @param string $context
     * @param string|null $token
     * @return array|null
     */
    public function find(int $id, string $context, ?string $token = null): ?array
    {
        $user = User::query()->with('attributes')->find($id);

        if ($user === null) {
            return null;
        }

        $attributes = $user->attributes;
        $role = (int) ($attributes->role ?? 0);
        $accessContext = $context === 'mgr' ? 0 : 1;

        // All safe user_attributes columns, plus the identifying users
        // columns. SessionStore::put() filters this payload through its
        // allowlist before it reaches the session.
        $snapshot = $attributes !== null ? $attributes->getAttributes() : [];

        $snapshot['id'] = (int) $user->getKey();
        $snapshot['username'] = (string) $user->username;
        $snapshot['role'] = $role;
        $snapshot['permissions'] = $this->permissions($role);
        $snapshot['docgroups'] = $this->docgroups($id, $accessContext);
        $snapshot['token'] = $token ?: md5((string) session_id());
        $snapshot['loaded_at'] = time();
        $snapshot['context'] = $context;

        return $snapshot;
    }

    /**
     * @param int $role
     * @return array
     */
    protected function permissions(int $role): array
    {
        if ($role <= 0) {
            return [];
        }

        $roleModel = UserRole::query()->find($role);

        if ($roleModel === null) {
            return [];
        }

        $permissions = $roleModel->toArray();
        $rolePermissions = RolePermissions::query()
            ->where('role_id', $role)
            ->pluck('permission')
            ->toArray();

        foreach ($rolePermissions as $permission) {
            if (is_string($permission) && $permission !== '') {
                $permissions[$permission] = 1;
            }
        }

        return $permissions;
    }

    /**
     * @param int $id
     * @param int $accessContext
     * @return array
     */
    protected function docgroups(int $id, int $accessContext): array
    {
        return MemberGroup::query()
            ->join('membergroup_access', function ($join) use ($accessContext) {
                $join->on('membergroup_access.membergroup', '=', 'member_groups.user_group');
                $join->on('membergroup_access.context', '=', \DB::raw((string) $accessContext));
            })
            ->where('member_groups.member', $id)
            ->pluck('documentgroup')
            ->map(static function ($documentgroup) {
                return (int) $documentgroup;
            })
            ->toArray();
    }
}
