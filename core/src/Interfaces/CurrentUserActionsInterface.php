<?php

namespace EvolutionCMS\Interfaces;

interface CurrentUserActionsInterface
{
    /**
     * Log the current user out of the given context.
     *
     * @param string $context
     * @return void
     */
    public function logout(string $context): void;
}
