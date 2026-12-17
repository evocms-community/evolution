<?php namespace EvolutionCMS\Services;

use EvolutionCMS\Models\SiteTmplvar;
use EvolutionCMS\Models\SiteTmplvarTemplate;
use EvolutionCMS\Models\UserRoleVar;

/**
 * Справочники template variables.
 *
 * Кэш ленивый и привязан к соединению. В долгоживущих процессах
 * (очереди, воркеры) после изменения TV/привязок вызывайте flush().
 */
class TvRegistry
{
    /** @var array<string, array{id_to_name: array<int, string>, name_to_id: array<string, int>, id_to_default: array<int, string|null>}> */
    protected static $definitions = [];

    /** @var array<string, array<int, array<int, int>>> */
    protected static $templates = [];

    /** @var array<string, array<int, array<int, int>>> */
    protected static $roles = [];

    /**
     * tmplvarid => name
     *
     * @return array<int, string>
     */
    public static function idToName(?string $connection = null): array
    {
        return static::definitions($connection)['id_to_name'];
    }

    /**
     * name => tmplvarid
     *
     * @return array<string, int>
     */
    public static function nameToId(?string $connection = null): array
    {
        return static::definitions($connection)['name_to_id'];
    }

    /**
     * tmplvarid => default_text
     *
     * @return array<int, string|null>
     */
    public static function idToDefaultText(?string $connection = null): array
    {
        return static::definitions($connection)['id_to_default'];
    }

    /**
     * templateid => [tmplvarid, ...]
     *
     * @return array<int, array<int, int>>
     */
    public static function templateIdToTvIds(?string $connection = null): array
    {
        $key = static::connectionKey($connection);

        if (!isset(static::$templates[$key])) {
            $map = [];

            foreach (SiteTmplvarTemplate::on($connection)->get(['templateid', 'tmplvarid']) as $row) {
                $map[(int) $row->templateid][] = (int) $row->tmplvarid;
            }

            static::$templates[$key] = $map;
        }

        return static::$templates[$key];
    }

    /**
     * roleid => [tmplvarid, ...]
     *
     * @return array<int, array<int, int>>
     */
    public static function roleIdToTvIds(?string $connection = null): array
    {
        $key = static::connectionKey($connection);

        if (!isset(static::$roles[$key])) {
            $map = [];

            foreach (UserRoleVar::on($connection)->get(['roleid', 'tmplvarid']) as $row) {
                $map[(int) $row->roleid][] = (int) $row->tmplvarid;
            }

            static::$roles[$key] = $map;
        }

        return static::$roles[$key];
    }

    /**
     * Сбрасывает кэш для соединения или для всех соединений.
     */
    public static function flush(?string $connection = null): void
    {
        if ($connection === null) {
            static::$definitions = [];
            static::$templates = [];
            static::$roles = [];

            return;
        }

        $key = static::connectionKey($connection);

        unset(static::$definitions[$key], static::$templates[$key], static::$roles[$key]);
    }

    /**
     * @return array{
     *     id_to_name: array<int, string>,
     *     name_to_id: array<string, int>,
     *     id_to_default: array<int, string|null>
     * }
     */
    protected static function definitions(?string $connection = null): array
    {
        $key = static::connectionKey($connection);

        if (isset(static::$definitions[$key])) {
            return static::$definitions[$key];
        }

        $idToName = [];
        $nameToId = [];
        $idToDefault = [];

        foreach (SiteTmplvar::on($connection)->get(['id', 'name', 'default_text']) as $tmplvar) {
            $id = (int) $tmplvar->id;
            $name = (string) $tmplvar->name;

            $idToDefault[$id] = $tmplvar->default_text;

            if ($name !== '') {
                $idToName[$id] = $name;

                if (!isset($nameToId[$name])) {
                    $nameToId[$name] = $id;
                }
            }
        }

        return static::$definitions[$key] = [
            'id_to_name' => $idToName,
            'name_to_id' => $nameToId,
            'id_to_default' => $idToDefault,
        ];
    }

    protected static function connectionKey(?string $connection = null): string
    {
        if ($connection === null) {
            $connection = (new SiteTmplvar())->getConnection()->getName();
        }

        return (string) $connection;
    }
}
