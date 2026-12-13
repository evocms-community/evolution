<?php

namespace EvolutionCMS\Services\CurrentUser;

use EvolutionCMS\Interfaces\CurrentUserActionsInterface;
use EvolutionCMS\UserManager\Facades\UserManager;

/**
 * User manager backed authentication actions.
 *
 * This adapter is the only place that knows how logout is performed today.
 * It can be replaced by a guard based implementation without touching the
 * current user service.
 */
class UserManagerActions implements CurrentUserActionsInterface
{
    /**
     * @param string $context
     * @return void
     */
    public function logout(string $context): void
    {
        UserManager::logout(['context' => $context]);
    }
}
