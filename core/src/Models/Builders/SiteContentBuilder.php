<?php namespace EvolutionCMS\Models\Builders;

use EvolutionCMS\Models\SiteContent;
use EvolutionCMS\Models\SiteTmplvar;
use EvolutionCMS\Models\SiteTmplvarContentvalue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Database\Eloquent\Model as EloquentModel;
use Illuminate\Database\Query\Expression;
use InvalidArgumentException;
use LogicException;

/**
 * Query builder for SiteContent with template variable support.
 *
 * Соединения и состояние TV хранятся на корневом билдере. Вложенные
 * where-группы получают отдельный билдер, но все TV-соединения
 * делегируют корню, поэтому один и тот же TV не присоединяется дважды.
 *
 * Особенности:
 *  - если select не задан, при первом TV-соединении выбирается base.*,
 *    чтобы одноимённые колонки join'а не перекрыли поля документа;
 *  - при ручном select квалифицируйте колонки базовой таблицей;
 *  - top-level orWhereTv() может пересечься с global scope (deleted = 0),
 *    поэтому для OR-условий предпочтительны whereAnyTv()/whereTvGroup().
 *
 * Пример:
 *   SiteContent::query()
 *       ->whereTv('price', '>', 100, 'UNSIGNED')
 *       ->whereTvGroup(fn (self $q) => $q
 *           ->whereTv('status', 'sale')
 *           ->orWhereTv('weight', '<', 50, 'UNSIGNED'))
 *       ->orderByTv('price', 'desc', 'UNSIGNED')
 *       ->withTv(); // TV в атрибутах моделей, без join'ов
 *
 * Дефолты:
 *   ->whereTv('price', '>', 100, 'UNSIGNED', true)
 *   ->orderByTv('price', 'desc', 'UNSIGNED', true)
 *   ->withTv('*', true)
 * В SQL это COALESCE(value, '<default_text>'), без второго join и подзапроса.
 * Отсутствующим значением считается только NULL (отсутствие строки), но не ''.
 */
class SiteContentBuilder extends Builder
{
    /** @var array<int, string> tmplvarid => alias */
    protected $tvJoins = [];

    /** @var array<string, int>|null TV name => tmplvarid */
    protected $tvIdsByName;

    /** @var array<string, array{alias: string, expression: string|\Illuminate\Database\Query\Expression}> */
    protected $tvSelects = [];

    /** @var array<string, string|\Illuminate\Database\Query\Expression> */
    protected $tvGroups = [];

    /** @var array<string, string|\Illuminate\Database\Query\Expression> */
    protected $tvOrders = [];

    /** @var self|null Корневой билдер для вложенных where-групп */
    protected $tvJoinTarget;

    /** @var string|null Базовая таблица или alias для TV-соединений */
    protected $tvBaseAlias;

    /** @var bool Включена ли загрузка TV в атрибуты моделей после выборки. */
    protected $tvLoadEnabled = false;

    /** @var bool Загружать все TV. */
    protected $tvLoadAll = false;

    /** @var array<int, string> tmplvarid => name для выборочной загрузки. */
    protected $tvLoadTvs = [];

    /** @var array<int, string>|null Кеш tmplvarid => name при загрузке всех TV. */
    protected $tvNamesById;

    /** @var array<int, string|null>|null Кеш tmplvarid => default_text. */
    protected $tvDefaultsById;

    /** @var bool Подставлять default_text для TV без сохранённого значения. */
    protected $tvLoadDefaults = false;

    /** @var bool Зарегистрирован ли afterQuery-обработчик загрузки. */
    protected $tvLoaderRegistered = false;

    /**
     * Корневой билдер, в котором живут соединения и состояние TV.
     */
    protected function root(): self
    {
        return $this->tvJoinTarget ?? $this;
    }

    /**
     * Переопределяет базовую таблицу/alias для TV join'ов.
     * Влияет только на последующие join'ы.
     */
    public function tvBase(string $alias): self
    {
        $this->root()->tvBaseAlias = $alias;

        return $this;
    }

    /**
     * Загружает значения TV в атрибуты моделей после выборки.
     *
     * Join'ы не используются: берутся id выбранных документов, по ним
     * одним запросом читаются значения из site_tmplvar_contentvalues.
     * Значения доступны как $model-><tv_name>, существующие атрибуты
     * с теми же именами перезаписываются.
     *
     * Если в select() нет id, значения не загружаются. cursor() обрабатывает
     * записи по одной, поэтому для него загрузка не пакетная.
     *
     * Если $withDefault = true, для TV без строки в site_tmplvar_contentvalues
     * подставляется default_text. Пустая строка значением по умолчанию
     * не считается — как и в SQL-фильтрах.
     *
     * @param string|array $tvs '*' для всех TV или массив имён.
     */
    public function withTv($tvs = '*', bool $withDefault = false): self
    {
        if ($this->tvJoinTarget !== null) {
            throw new LogicException('withTv() is not allowed inside whereTvGroup().');
        }

        $root = $this->root();
        $root->tvLoadEnabled = true;

        if ($withDefault) {
            $root->tvLoadDefaults = true;
        }

        if ($tvs === '*') {
            $root->tvLoadAll = true;
        } elseif (is_array($tvs)) {
            if (empty($tvs)) {
                throw new InvalidArgumentException(
                    'withTv() requires "*" or a non-empty array of TV names.'
                );
            }

            foreach ($tvs as $name) {
                if (!is_string($name) || trim($name) === '') {
                    throw new InvalidArgumentException('TV names must be non-empty strings.');
                }

                if (!$root->tvLoadAll) {
                    $name = trim($name);
                    $tvId = $root->resolveTvId($name);
                    $root->tvLoadTvs[$tvId] = $name;
                }
            }
        } else {
            throw new InvalidArgumentException('withTv() accepts "*" or an array of TV names.');
        }

        $root->registerTvLoader();

        return $this;
    }

    /**
     * where tv.value <operator> value
     *
     * Поддерживаются формы:
     *   whereTv('price', 100)
     *   whereTv('price', '>=', 100)
     *   whereTv('price', '>=', 100, 'UNSIGNED')
     *   whereTv('price', '>=', 100, 'UNSIGNED', true)
     *
     * Последний аргумент $withDefault подставляет default_text, если строки
     * значения у документа нет.
     */
    public function whereTv($tv, $operator = null, $value = null, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvWhere($tv, $operator, $value, 'and', $cast, $withDefault, func_num_args());
    }

    public function orWhereTv($tv, $operator = null, $value = null, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvWhere($tv, $operator, $value, 'or', $cast, $withDefault, func_num_args());
    }

    public function whereTvIn($tv, array $values, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvIn($tv, $values, 'and', false, $cast, $withDefault);
    }

    /**
     * where tv.value in (...)
     */
    public function orWhereTvIn($tv, array $values, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvIn($tv, $values, 'or', false, $cast, $withDefault);
    }

    public function whereTvNotIn($tv, array $values, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvIn($tv, $values, 'and', true, $cast, $withDefault);
    }

    public function orWhereTvNotIn($tv, array $values, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvIn($tv, $values, 'or', true, $cast, $withDefault);
    }

    public function whereTvBetween($tv, $from, $to, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvBetween($tv, $from, $to, 'and', false, $cast, $withDefault);
    }

    /**
     * where tv.value between $from and $to
     */
    public function orWhereTvBetween($tv, $from, $to, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvBetween($tv, $from, $to, 'or', false, $cast, $withDefault);
    }

    public function whereTvNotBetween($tv, $from, $to, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvBetween($tv, $from, $to, 'and', true, $cast, $withDefault);
    }

    public function orWhereTvNotBetween($tv, $from, $to, ?string $cast = null, bool $withDefault = false): self
    {
        return $this->addTvBetween($tv, $from, $to, 'or', true, $cast, $withDefault);
    }

    public function whereTvLike($tv, $value, bool $withDefault = false): self
    {
        return $this->addTvLike($tv, $value, 'and', false, $withDefault);
    }

    /**
     * where tv.value like $value
     */
    public function orWhereTvLike($tv, $value, bool $withDefault = false): self
    {
        return $this->addTvLike($tv, $value, 'or', false, $withDefault);
    }

    public function whereTvNotLike($tv, $value, bool $withDefault = false): self
    {
        return $this->addTvLike($tv, $value, 'and', true, $withDefault);
    }

    public function orWhereTvNotLike($tv, $value, bool $withDefault = false): self
    {
        return $this->addTvLike($tv, $value, 'or', true, $withDefault);
    }

    public function whereTvFullText($tv, $value, array $options = []): self
    {
        return $this->addTvFullText($tv, $value, $options, 'and');
    }

    /**
     * or where match(tv.value) against (...)
     */
    public function orWhereTvFullText($tv, $value, array $options = []): self
    {
        return $this->addTvFullText($tv, $value, $options, 'or');
    }

    public function whereTvNull($tv, bool $withDefault = false): self
    {
        return $this->addTvNull($tv, 'and', false, $withDefault);
    }

    /**
     * Документы без значения TV (left join даёт NULL).
     */
    public function orWhereTvNull($tv, bool $withDefault = false): self
    {
        return $this->addTvNull($tv, 'or', false, $withDefault);
    }

    public function whereTvNotNull($tv, bool $withDefault = false): self
    {
        return $this->addTvNull($tv, 'and', true, $withDefault);
    }

    public function orWhereTvNotNull($tv, bool $withDefault = false): self
    {
        return $this->addTvNull($tv, 'or', true, $withDefault);
    }

    /**
     * OR-группа TV-условий.
     *
     * Условие: [tv, value], [tv, operator, value, cast]
     * или [tv, operator, value, cast, withDefault].
     */
    public function whereAnyTv(array $conditions): self
    {
        $conditions = $this->normalizeTvConditions($conditions);

        return $this->whereTvGroup(function (self $query) use ($conditions) {
            foreach ($conditions as $index => $condition) {
                $method = $index === 0 ? 'whereTv' : 'orWhereTv';
                $query->{$method}(...$condition);
            }
        });
    }

    /**
     * AND-набор TV-условий. Группа не нужна.
     */
    public function whereAllTv(array $conditions): self
    {
        foreach ($this->normalizeTvConditions($conditions) as $condition) {
            $this->whereTv(...$condition);
        }

        return $this;
    }

    /**
     * Вложенная группа условий с доступом к TV-методам.
     * Join'ы из группы добавляются в корневой запрос, в группу попадают
     * только WHERE-условия. Внутри группы запрещены select/order/limit.
     */
    public function whereTvGroup(\Closure $callback): self
    {
        return $this->addTvGroup($callback, 'and');
    }

    public function orWhereTvGroup(\Closure $callback): self
    {
        return $this->addTvGroup($callback, 'or');
    }

    /**
     * Сортировка по TV. При наличии GROUP BY требует groupByTv()
     * с тем же cast для этого TV.
     */
    public function orderByTv($tv, string $direction = 'asc', ?string $cast = null, bool $withDefault = false): self
    {
        if ($this->tvJoinTarget !== null) {
            throw new LogicException('orderByTv() is not allowed inside whereTvGroup().');
        }

        $direction = $this->normalizeDirection($direction);

        $root = $this->root();
        $tvId = $root->resolveTvId($tv);
        $key = $this->tvKey($tvId, $cast, $withDefault);
        $alias = $this->joinTvId($tvId);
        $expression = $this->tvValue($alias, $cast, $tvId, $withDefault);

        $root->tvOrders[$key] = $expression;

        if (!empty($this->getQuery()->groups) && !isset($root->tvGroups[$key])) {
            throw new LogicException(
                'orderByTv() requires groupByTv() with the same cast and default flag when GROUP BY is used.'
            );
        }

        $this->orderBy($expression, $direction);

        return $this;
    }

    /**
     * Группировка по TV. Значение TV автоматически добавляется в SELECT
     * под alias'ом tv_<name> (или $as). При коллизии alias нужно задать $as явно.
     */
    public function groupByTv($tv, ?string $cast = null, ?string $as = null, bool $withDefault = false): self
    {
        if ($this->tvJoinTarget !== null) {
            throw new LogicException('groupByTv() is not allowed inside whereTvGroup().');
        }

        $root = $this->root();
        $tvId = $root->resolveTvId($tv);
        $key = $this->tvKey($tvId, $cast, $withDefault);

        if (isset($root->tvSelects[$key])) {
            if ($as !== null && $as !== $root->tvSelects[$key]['alias']) {
                throw new InvalidArgumentException(
                    'Alias is already defined for this TV and cast.'
                );
            }

            return $this;
        }

        $alias = $root->joinTvId($tvId);
        $expression = $this->tvValue($alias, $cast, $tvId, $withDefault);
        $selectAlias = $as ?? $root->defaultTvAlias($tv, $tvId);

        $root->assertSelectAliasFree($selectAlias);

        $root->tvSelects[$key] = [
            'alias' => $selectAlias,
            'expression' => $expression,
        ];
        $root->tvGroups[$key] = $expression;

        $this->getQuery()->groupBy($expression);

        // Сразу, чтобы toSql() показывал TV-колонку без выполнения запроса.
        $root->applyTvSelect($root->tvSelects[$key]);

        return $this;
    }

    /**
     * Перед выполнением запроса проверяем GROUP BY/ORDER BY и досыпаем
     * TV-селекты, если их сбросили последующим select().
     *
     * Переопределяем applyScopes(), а не toBase(): get() и курсоры
     * выполняют запрос через applyScopes() и не вызывают toBase().
     */
    public function applyScopes()
    {
        $builder = parent::applyScopes();

        $builder->assertTvOrdersAreGrouped();
        $builder->ensureTvSelects();

        return $builder;
    }

    protected function addTvWhere($tv, $operator, $value, string $boolean, ?string $cast, bool $withDefault, int $argumentCount): self
    {
        if ($argumentCount < 2) {
            throw new InvalidArgumentException('whereTv() requires a TV and a value.');
        }

        // Форма «только значение» определяется по оператору, а не по числу
        // аргументов: иначе named-аргумент withDefault: true ломает
        // whereTv('price', 100, withDefault: true).
        if ($value === null && $cast === null && !$this->isTvOperator($operator)) {
            [$value, $operator] = [$operator, '='];
        }

        $operator = $this->normalizeOperator($operator);
        $this->normalizeCast($cast);

        $root = $this->root();
        $tvId = $root->resolveTvId($tv);
        $alias = $root->joinTvId($tvId);

        $this->where(
            $this->tvValue($alias, $cast, $tvId, $withDefault),
            $operator,
            $value,
            $boolean
        );

        return $this;
    }

    protected function addTvIn($tv, array $values, string $boolean, bool $not, ?string $cast, bool $withDefault): self
    {
        $this->normalizeCast($cast);

        $root = $this->root();
        $tvId = $root->resolveTvId($tv);
        $alias = $root->joinTvId($tvId);
        $method = $boolean === 'or'
            ? ($not ? 'orWhereNotIn' : 'orWhereIn')
            : ($not ? 'whereNotIn' : 'whereIn');

        $this->{$method}($this->tvValue($alias, $cast, $tvId, $withDefault), $values);

        return $this;
    }

    protected function addTvBetween($tv, $from, $to, string $boolean, bool $not, ?string $cast, bool $withDefault): self
    {
        $this->normalizeCast($cast);

        $root = $this->root();
        $tvId = $root->resolveTvId($tv);
        $alias = $root->joinTvId($tvId);
        $method = $boolean === 'or'
            ? ($not ? 'orWhereNotBetween' : 'orWhereBetween')
            : ($not ? 'whereNotBetween' : 'whereBetween');

        $this->{$method}($this->tvValue($alias, $cast, $tvId, $withDefault), [$from, $to]);

        return $this;
    }

    protected function addTvLike($tv, $value, string $boolean, bool $not, bool $withDefault): self
    {
        $root = $this->root();
        $tvId = $root->resolveTvId($tv);
        $alias = $root->joinTvId($tvId);

        $this->where(
            $this->tvValue($alias, null, $tvId, $withDefault),
            $not ? 'not like' : 'like',
            $value,
            $boolean
        );

        return $this;
    }

    protected function addTvFullText($tv, $value, array $options, string $boolean): self
    {
        $alias = $this->joinTv($tv);

        $this->getQuery()->whereFullText(
            $alias . '.value',
            $value,
            $options,
            $boolean
        );

        return $this;
    }

    protected function addTvNull($tv, string $boolean, bool $not, bool $withDefault): self
    {
        $root = $this->root();
        $tvId = $root->resolveTvId($tv);
        $alias = $root->joinTvId($tvId);
        $column = $this->tvValue($alias, null, $tvId, $withDefault);

        if ($not) {
            $this->getQuery()->whereNotNull($column, $boolean);
        } else {
            $this->getQuery()->whereNull($column, $boolean);
        }

        return $this;
    }

    protected function addTvGroup(\Closure $callback, string $boolean): self
    {
        $group = new static($this->getQuery()->forNestedWhere());
        $group->setModel($this->getModel());
        $group->tvJoinTarget = $this->root();

        $callback($group);

        $groupQuery = $group->getQuery();

        if (
            !empty($groupQuery->joins) ||
            !empty($groupQuery->orders) ||
            !empty($groupQuery->columns) ||
            !empty($groupQuery->havings) ||
            $groupQuery->limit !== null ||
            $groupQuery->offset !== null
        ) {
            throw new LogicException(
                'TV where group may only contain where conditions.'
            );
        }

        $this->getQuery()->addNestedWhereQuery($groupQuery, $boolean);

        return $this;
    }

    protected function normalizeTvConditions(array $conditions): array
    {
        if (empty($conditions) || !array_is_list($conditions)) {
            throw new InvalidArgumentException(
                'TV conditions must be a non-empty list of condition arrays.'
            );
        }

        foreach ($conditions as $condition) {
            if (
                !is_array($condition) ||
                !array_is_list($condition) ||
                count($condition) < 2 ||
                count($condition) > 5
            ) {
                throw new InvalidArgumentException(
                    'Each TV condition must be [tv, value] or [tv, operator, value, cast, withDefault].'
                );
            }
        }

        return $conditions;
    }

    /**
     * Возвращает alias TV-колонки и добавляет join, если его ещё нет.
     */
    protected function joinTv($tv): string
    {
        return $this->joinTvId($this->root()->resolveTvId($tv));
    }

    /**
     * Добавляет join для уже разрешённого tmplvarid.
     */
    protected function joinTvId(int $tvId): string
    {
        $root = $this->root();

        if (isset($root->tvJoins[$tvId])) {
            return $root->tvJoins[$tvId];
        }

        $alias = 'tvc_' . $tvId;
        $base = $root->tvBaseAlias();
        $table = (new SiteTmplvarContentvalue())->getTable();

        $root->leftJoin($table . ' as ' . $alias, function ($join) use ($base, $alias, $tvId) {
            $join->on($base . '.id', '=', $alias . '.contentid')
                 ->where($alias . '.tmplvarid', '=', $tvId);
        });

        // Без явного select запрос выберет *, и одноимённые колонки
        // joined-таблицы (id) затрут поля документа при гидрации.
        $columns = $root->getQuery()->columns;
        if ($columns === null || $columns === ['*']) {
            $root->getQuery()->select($base . '.*');
        }

        return $root->tvJoins[$tvId] = $alias;
    }

    /**
     * Пока принимаем id или имя TV. Резолв имени может быть заменён
     * на более сложную логику без изменения остального кода.
     */
    protected function resolveTvId($tv): int
    {
        $root = $this->root();

        if ($tv instanceof SiteTmplvar) {
            return (int) $tv->getKey();
        }

        if (is_int($tv) || ctype_digit((string) $tv)) {
            return (int) $tv;
        }

        if (is_string($tv) && $tv !== '') {
            if ($root->tvIdsByName === null) {
                $root->tvIdsByName = SiteContent::tvNameToId(
                    $root->getQuery()->getConnection()->getName()
                );
            }

            if (isset($root->tvIdsByName[$tv])) {
                return $root->tvIdsByName[$tv];
            }

            throw new InvalidArgumentException("Template variable [{$tv}] was not found.");
        }

        throw new InvalidArgumentException('TV must be an id, name or SiteTmplvar instance.');
    }

    /**
     * Регистрирует пост-обработку результатов. afterQuery покрывает
     * get/first/find/paginate/chunk/lazy, relations и cursor.
     */
    protected function registerTvLoader(): void
    {
        if ($this->tvLoaderRegistered) {
            return;
        }

        $this->tvLoaderRegistered = true;

        $this->afterQuery(function ($result) {
            if ($result instanceof EloquentCollection) {
                $this->attachTvValues($result);
            }

            return $result;
        });
    }

    /**
     * Догружает значения TV для уже выбранных моделей.
     * Используются отдельные запросы, без join'ов к основному запросу.
     */
    protected function attachTvValues(EloquentCollection $models): void
    {
        if (!$this->tvLoadEnabled || $models->isEmpty()) {
            return;
        }

        $ids = [];
        foreach ($models as $model) {
            if (!$model instanceof EloquentModel) {
                continue;
            }

            $id = $model->getKey();

            if ($id !== null && $id !== '') {
                $ids[(int) $id] = (int) $id;
            }
        }

        if (empty($ids)) {
            return;
        }

        $namesById = $this->tvLoadAll ? $this->tvNamesById() : $this->tvLoadTvs;

        if (empty($namesById)) {
            return;
        }

        $defaults = [];
        if ($this->tvLoadDefaults) {
            $allDefaults = $this->tvDefaultsById();

            foreach (array_keys($namesById) as $tvId) {
                if (($allDefaults[$tvId] ?? null) !== null) {
                    $defaults[$tvId] = (string) $allDefaults[$tvId];
                }
            }
        }

        $connection = $this->getQuery()->getConnection()->getName();

        $query = SiteTmplvarContentvalue::on($connection)
            ->whereIn('contentid', array_values($ids));

        if (!$this->tvLoadAll) {
            $query->whereIn('tmplvarid', array_keys($namesById));
        }

        $grouped = [];
        foreach ($query->get(['contentid', 'tmplvarid', 'value']) as $row) {
            $tvId = (int) $row->tmplvarid;

            if (!isset($namesById[$tvId])) {
                continue;
            }

            $grouped[(int) $row->contentid][$namesById[$tvId]] = $row->value;
        }

        if (empty($grouped) && empty($defaults)) {
            return;
        }

        foreach ($models as $model) {
            if (!$model instanceof EloquentModel) {
                continue;
            }

            $id = $model->getKey();

            if ($id === null || $id === '') {
                continue;
            }

            $values = $grouped[(int) $id] ?? [];

            // Дефолт только при отсутствии строки значения. Пустая строка
            // остаётся пустой — так же ведёт себя COALESCE в фильтрах.
            foreach ($defaults as $tvId => $default) {
                $name = $namesById[$tvId];

                if (!array_key_exists($name, $values)) {
                    $values[$name] = $default;
                }
            }

            if (empty($values)) {
                continue;
            }

            // syncOriginal, иначе save() попытается записать TV-колонки
            // в site_content. array_replace, чтобы не потерять числовые
            // имена TV при переиндексации.
            $model->setRawAttributes(
                array_replace($model->getAttributes(), $values),
                true
            );
        }
    }

    /**
     * @return array<int, string>
     */
    protected function tvNamesById(): array
    {
        if ($this->tvNamesById !== null) {
            return $this->tvNamesById;
        }

        $connection = $this->getQuery()->getConnection()->getName();

        return $this->tvNamesById = SiteContent::tvIdToName($connection);
    }

    /**
     * @return array<int, string|null>
     */
    protected function tvDefaultsById(): array
    {
        if ($this->tvDefaultsById !== null) {
            return $this->tvDefaultsById;
        }

        $connection = $this->getQuery()->getConnection()->getName();

        return $this->tvDefaultsById = SiteContent::tvIdToDefaultText($connection);
    }

    protected function tvBaseAlias(): string
    {
        $root = $this->root();

        if ($root->tvBaseAlias !== null) {
            return $root->tvBaseAlias;
        }

        $from = $this->getQuery()->from;

        if (is_string($from) && preg_match('/\s+(?:as\s+)?([a-zA-Z_][a-zA-Z0-9_]*)$/i', $from, $matches)) {
            return $matches[1];
        }

        return $this->getModel() ? $this->getModel()->getTable() : 'site_content';
    }

    /**
     * SQL-выражение значения TV.
     *
     * При $withDefault отсутствующая строка значения заменяется на
     * default_text. Литерал подставляется через PDO::quote(), поэтому
     * дополнительный join или скалярный подзапрос не нужны, а СУБД
     * сворачивает COALESCE с константой.
     *
     * @return string|\Illuminate\Database\Query\Expression
     */
    protected function tvValue(string $alias, ?string $cast = null, ?int $tvId = null, bool $withDefault = false)
    {
        $query = $this->getQuery();
        $column = $alias . '.value';
        $coalesce = false;

        if ($withDefault && $tvId !== null) {
            $default = $this->tvDefaultText($tvId);

            if ($default !== null) {
                $column = 'COALESCE(' . $query->getGrammar()->wrap($column) . ', '
                    . $query->getConnection()->getPdo()->quote($default) . ')';
                $coalesce = true;
            }
        }

        if ($cast === null || trim($cast) === '') {
            return $coalesce ? $query->raw($column) : $column;
        }

        if (!$coalesce) {
            $column = $query->getGrammar()->wrap($column);
        }

        return $query->raw(
            'CAST(' . $column . ' AS ' . $this->normalizeCast($cast) . ')'
        );
    }

    /**
     * default_text для TV; null означает отсутствие значения по умолчанию.
     */
    protected function tvDefaultText(int $tvId): ?string
    {
        $root = $this->root();

        if ($root->tvDefaultsById === null) {
            $root->tvDefaultsById = SiteContent::tvIdToDefaultText(
                $root->getQuery()->getConnection()->getName()
            );
        }

        return $root->tvDefaultsById[$tvId] ?? null;
    }

    protected function isTvOperator($operator): bool
    {
        return is_string($operator)
            && in_array(strtolower(trim($operator)), ['=', '!=', '<>', '>', '>=', '<', '<='], true);
    }

    protected function normalizeCast(?string $cast): ?string
    {
        if ($cast === null || trim($cast) === '') {
            return null;
        }

        $cast = strtoupper(trim($cast));

        if (in_array($cast, ['UNSIGNED', 'SIGNED', 'DATE', 'DATETIME'], true)) {
            return $cast;
        }

        if (preg_match('/^DECIMAL(?:\(\d+(?:,\d+)?\))?$/', $cast)) {
            return $cast;
        }

        throw new InvalidArgumentException("Unsupported TV cast [{$cast}].");
    }

    protected function normalizeOperator($operator): string
    {
        $operator = is_string($operator) ? strtolower(trim($operator)) : '';

        if (!in_array($operator, ['=', '!=', '<>', '>', '>=', '<', '<='], true)) {
            throw new InvalidArgumentException("Unsupported TV operator [{$operator}].");
        }

        return $operator;
    }

    protected function normalizeDirection(string $direction): string
    {
        $direction = strtolower(trim($direction));

        if (!in_array($direction, ['asc', 'desc'], true)) {
            throw new InvalidArgumentException("Unsupported sort direction [{$direction}].");
        }

        return $direction;
    }

    protected function tvKey(int $tvId, ?string $cast, bool $withDefault = false): string
    {
        return $tvId . '|' . ($this->normalizeCast($cast) ?? '') . '|' . (int) $withDefault;
    }

    protected function defaultTvAlias($tv, int $tvId): string
    {
        $name = $tv instanceof SiteTmplvar ? $tv->name : $tv;

        if (is_string($name) && !ctype_digit($name)) {
            $name = trim(preg_replace('/[^A-Za-z0-9_]+/', '_', $name), '_');

            if ($name !== '') {
                return 'tv_' . $name;
            }
        }

        return 'tv_' . $tvId;
    }

    protected function assertSelectAliasFree(string $alias): void
    {
        foreach ($this->tvSelects as $select) {
            if (strtolower($select['alias']) === strtolower($alias)) {
                throw new InvalidArgumentException(
                    "TV alias [{$alias}] is already used. Pass \$as explicitly."
                );
            }
        }

        foreach ((array) $this->getQuery()->columns as $column) {
            $column = $this->expressionToString($column);

            if (strtolower($column) === strtolower($alias)) {
                throw new InvalidArgumentException(
                    "TV alias [{$alias}] is already used. Pass \$as explicitly."
                );
            }

            if (preg_match('/\bas\s+[`"]?([^`"\s]+)[`"]?\s*$/i', $column, $matches)) {
                if (strtolower($matches[1]) === strtolower($alias)) {
                    throw new InvalidArgumentException(
                        "TV alias [{$alias}] is already used. Pass \$as explicitly."
                    );
                }
            }
        }
    }

    protected function applyTvSelect(array $select): void
    {
        $query = $this->getQuery();

        if ($query->columns === null) {
            $query->select($this->tvBaseAlias() . '.*');
        }

        $sql = $query->getGrammar()->wrap($select['expression'])
            . ' as ' . $query->getGrammar()->wrap($select['alias']);

        foreach ((array) $query->columns as $column) {
            if ($this->expressionToString($column) === $sql) {
                return;
            }
        }

        $query->addSelect($query->raw($sql));
    }

    /**
     * Приводит колонку/выражение к строке. В новых версиях Illuminate
     * Expression::getValue() принимает грамматику и не имеет __toString().
     *
     * @param mixed $value
     */
    protected function expressionToString($value): string
    {
        if ($value instanceof Expression) {
            return (string) $value->getValue($this->getQuery()->getGrammar());
        }

        return (string) $value;
    }

    protected function ensureTvSelects(): void
    {
        foreach ($this->tvSelects as $select) {
            $this->applyTvSelect($select);
        }
    }

    protected function assertTvOrdersAreGrouped(): void
    {
        if (empty($this->getQuery()->groups) || empty($this->tvOrders)) {
            return;
        }

        foreach (array_keys($this->tvOrders) as $key) {
            if (!isset($this->tvGroups[$key])) {
                throw new LogicException(
                    'orderByTv() requires groupByTv() with the same cast and default flag when GROUP BY is used.'
                );
            }
        }
    }
}
