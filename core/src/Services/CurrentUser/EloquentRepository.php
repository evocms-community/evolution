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

        return [
            'id' => (int) $user->getKey(),
            'username' => (string) $user->username,
            'fullname' => (string) ($attributes->fullname ?? ''),
            'email' => (string) ($attributes->email ?? ''),
            'validated' => true,
            'role' => $role,
            'permissions' => $this->permissions($role),
            'docgroups' => $this->docgroups($id, $accessContext),
            'token' => $token ?: md5((string) session_id()),
            'lastlogin' => (int) ($attributes->lastlogin ?? 0),
            'logincount' => (int) ($attributes->logincount ?? 0),
            'failedlogins' => (int) ($attributes->failedlogincount ?? 0),
            'loaded_at' => time(),
            'context' => $context,
        ];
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
