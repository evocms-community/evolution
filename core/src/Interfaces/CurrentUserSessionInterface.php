<?php

namespace EvolutionCMS\Interfaces;

interface CurrentUserSessionInterface
{
    /**
     * Read the normalized current user snapshot from the session.
     *
     * @param string $context
     * @return array|null
     */
    public function get(string $context): ?array;

    /**
     * Store the normalized current user snapshot in the session.
     *
     * @param string $context
     * @param array $data
     * @return void
     */
    public function put(string $context, array $data): void;

    /**
     * Remove the current user snapshot for the context.
     *
     * @param string $context
     * @return void
     */
    public function forget(string $context): void;
}
