<?php

namespace EvolutionCMS\Interfaces;

interface CurrentUserRepositoryInterface
{
    /**
     * Build a fresh current user snapshot.
     *
     * @param int $id
     * @param string $context
     * @param string|null $token
     * @return array|null
     */
    public function find(int $id, string $context, ?string $token = null): ?array;
}
