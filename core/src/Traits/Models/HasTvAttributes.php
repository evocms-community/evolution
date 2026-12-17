<?php namespace EvolutionCMS\Traits\Models;

use EvolutionCMS\Services\TvRegistry;

/**
 * Сохранение template variables как атрибутов модели.
 *
 * Значения TV не входят в таблицу модели: они забираются перед save()
 * и пишутся в отдельную таблицу значений. Наследник задаёт таблицу
 * значений, колонку владельца и список TV, привязанных к модели.
 *
 * Значения (включая пустые строки и значения по умолчанию) сохраняются
 * как есть; null приводится к ''.
 */
trait HasTvAttributes
{
    /** @var array<string, array<string, int>> Кэш колонок таблицы: connection|table => [column => 0] */
    protected static $tvColumnCache = [];

    /**
     * Класс модели, в которой хранятся значения TV.
     *
     * @return class-string<\Illuminate\Database\Eloquent\Model>
     */
    abstract protected function tvValueModelClass(): string;

    /**
     * Колонка владельца в таблице значений TV (contentid, userid, ...).
     */
    abstract protected function tvOwnerColumn(): string;

    /**
     * tmplvarid, привязанные к текущей модели (шаблон документа, роль пользователя).
     *
     * @return array<int, int>
     */
    abstract protected function tvBoundTvIds(): array;

    /**
     * Разрешает TV-атрибуты при массовом заполнении: имена TV не входят
     * в колонки модели, но принимаются наравне с обычными атрибутами.
     */
    public function fill(array $attributes)
    {
        if (empty($attributes)) {
            return parent::fill($attributes);
        }

        // Не-fillable ключи — единственные кандидаты в TV. Для обычного
        // массового заполнения справочники и схема не нужны.
        $unknown = array_diff_key($attributes, array_flip($this->getFillable()));

        if (!empty($unknown)) {
            $unknown = array_diff_key($unknown, $this->tvColumnNames());

            if (!empty($unknown)) {
                $nameToId = TvRegistry::nameToId($this->getConnectionName());

                foreach ($unknown as $key => $value) {
                    if (isset($nameToId[$key])) {
                        $this->setAttribute($key, $value);
                        unset($attributes[$key]);
                    }
                }
            }
        }

        return parent::fill($attributes);
    }

    /**
     * Сохраняет модель и синхронизирует TV-атрибуты с таблицей значений.
     */
    public function save(array $options = [])
    {
        $tvValues = $this->extractTvAttributes();

        try {
            $saved = parent::save($options);
        } finally {
            $this->restoreTvAttributes($tvValues);
        }

        if ($saved && !empty($tvValues)) {
            $this->persistTvAttributes($tvValues);

            // TV-атрибуты либо сохранены, либо осознанно проигнорированы
            // (не привязаны к шаблону/роли). В обоих случаях модель чистая.
            $this->syncOriginalAttributes(array_keys($tvValues));
        }

        return $saved;
    }

    /**
     * Забирает TV-атрибуты из модели, чтобы они не попали в INSERT/UPDATE
     * таблицы модели. На редактировании сохраняются только изменённые TV.
     *
     * @return array<string, array{id: int, value: mixed, persist: bool}>
     */
    protected function extractTvAttributes(): array
    {
        $attributes = $this->getAttributes();

        if (empty($attributes)) {
            return [];
        }

        // Атрибуты, которых нет среди колонок модели, — единственные
        // кандидаты в TV. Без них справочники TV не нужны.
        $candidates = array_diff_key($attributes, $this->tvColumnNames());

        if (empty($candidates)) {
            return [];
        }

        $nameToId = TvRegistry::nameToId($this->getConnectionName());
        $bound = array_flip($this->tvBoundTvIds());

        $tvValues = [];

        foreach ($candidates as $key => $value) {
            if (!isset($nameToId[$key])) {
                continue;
            }

            $tvId = $nameToId[$key];

            $tvValues[$key] = [
                'id' => $tvId,
                'value' => $value === null ? '' : $value,
                'persist' => isset($bound[$tvId]) && (!$this->exists || $this->isDirty($key)),
            ];

            // TV-полей нет в таблице модели, иначе INSERT/UPDATE упадёт.
            unset($this->attributes[$key]);
        }

        return $tvValues;
    }

    /**
     * Колонки таблицы модели с учётом соединения.
     *
     * @return array<string, int>
     */
    protected function tvColumnNames(): array
    {
        $key = $this->getConnectionName() . '|' . $this->getTable();

        if (!isset(static::$tvColumnCache[$key])) {
            static::$tvColumnCache[$key] = array_flip(
                $this->getConnection()->getSchemaBuilder()->getColumnListing($this->getTable())
            );
        }

        return static::$tvColumnCache[$key];
    }

    /**
     * @param array<string, array{id: int, value: mixed, persist: bool}> $tvValues
     */
    protected function restoreTvAttributes(array $tvValues): void
    {
        foreach ($tvValues as $name => $tv) {
            $this->attributes[$name] = $tv['value'];
        }
    }

    /**
     * @param array<string, array{id: int, value: mixed, persist: bool}> $tvValues
     */
    protected function persistTvAttributes(array $tvValues): void
    {
        $ownerId = $this->getKey();

        if ($ownerId === null || $ownerId === '') {
            return;
        }

        $connection = $this->getConnectionName();
        $owner = $this->tvOwnerColumn();
        $valueModel = $this->tvValueModelClass();

        foreach ($tvValues as $tv) {
            if (!$tv['persist']) {
                continue;
            }

            $valueModel::on($connection)->updateOrCreate(
                [$owner => $ownerId, 'tmplvarid' => $tv['id']],
                ['value' => $tv['value']]
            );
        }
    }
}
