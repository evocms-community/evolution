<?php namespace EvolutionCMS\Models\Builders;

use EvolutionCMS\Models\UserValue;
use EvolutionCMS\Services\TvRegistry;

/**
 * Query builder for User with template variable support.
 *
 * TV пользователей привязаны к роли (user_role_vars), а значения хранятся
 * в user_values. Вся логика фильтров, сортировки, группировки и загрузки
 * живёт в {@see TvBuilder}.
 */
class UserBuilder extends TvBuilder
{
    protected function tvValueModelClass(): string
    {
        return UserValue::class;
    }

    protected function tvOwnerColumn(): string
    {
        return 'userid';
    }

    protected function tvAliasPrefix(): string
    {
        return 'tvu_';
    }

    protected function tvNameToId(): array
    {
        return TvRegistry::nameToId($this->connectionName());
    }

    protected function tvIdToName(): array
    {
        return TvRegistry::idToName($this->connectionName());
    }
}
