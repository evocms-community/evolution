<?php

namespace EvolutionCMS\Services\CurrentUser;

use EvolutionCMS\Interfaces\CurrentUserRepositoryInterface;
use EvolutionCMS\Models\MemberGroup;
use EvolutionCMS\Models\RolePermissions;
use EvolutionCMS\Models\UserRole;
use EvolutionCMS\UserManager\Facades\UserManager;

/**
 * UserManager backed snapshot builder.
 *
 * User data is loaded through UserManager::get() so the refresh path shares
 * the same source as the rest of the user subsystem.
 */
class UserManagerRepository implements CurrentUserRepositoryInterface
{
    /**
     * @param int $id
     * @param string $context
     * @param string|null $token
     * @return array|null
     */
    public function find(int $id, string $context, ?string $token = null): ?array
    {
        $user = UserManager::get($id);

        if ($user === null) {
            return null;
        }

        $attributes = $user->attributes;
        $role = (int) ($attributes->role ?? 0);
        $accessContext = $context === 'mgr' ? 0 : 1;

        // user_attributes columns plus users columns and any TV values
        // attached to the User model. SessionStore::put() filters and
        // normalizes the payload.
        $snapshot = $attributes !== null ? $attributes->getAttributes() : [];
        $snapshot = array_merge($snapshot, $user->getAttributes());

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
