<?php namespace EvolutionCMS\Models;

use EvolutionCMS\Models\Builders\UserBuilder;
use EvolutionCMS\Services\TvRegistry;
use Illuminate\Database\Eloquent;
use EvolutionCMS\Traits;

/**
 * EvolutionCMS\Models\WebUser
 *
 * @property int $id
 * @property string $username
 * @property string $password
 * @property string $cachepwd
 * @property string $refresh_token
 * @property string $access_token
 * @property string $valid_to
 *
 * TV query builder
 * @method static UserBuilder query()
 * @method static UserBuilder tvBase(string $alias)
 * @method static UserBuilder whereTv($tv, $operator = null, $value = null, ?string $cast = null)
 * @method static UserBuilder orWhereTv($tv, $operator = null, $value = null, ?string $cast = null)
 * @method static UserBuilder whereTvIn($tv, array $values, ?string $cast = null)
 * @method static UserBuilder orWhereTvIn($tv, array $values, ?string $cast = null)
 * @method static UserBuilder whereTvNotIn($tv, array $values, ?string $cast = null)
 * @method static UserBuilder orWhereTvNotIn($tv, array $values, ?string $cast = null)
 * @method static UserBuilder whereTvBetween($tv, $from, $to, ?string $cast = null)
 * @method static UserBuilder orWhereTvBetween($tv, $from, $to, ?string $cast = null)
 * @method static UserBuilder whereTvNotBetween($tv, $from, $to, ?string $cast = null)
 * @method static UserBuilder orWhereTvNotBetween($tv, $from, $to, ?string $cast = null)
 * @method static UserBuilder whereTvLike($tv, $value)
 * @method static UserBuilder orWhereTvLike($tv, $value)
 * @method static UserBuilder whereTvNotLike($tv, $value)
 * @method static UserBuilder orWhereTvNotLike($tv, $value)
 * @method static UserBuilder whereTvFullText($tv, $value, array $options = [])
 * @method static UserBuilder orWhereTvFullText($tv, $value, array $options = [])
 * @method static UserBuilder whereTvNull($tv)
 * @method static UserBuilder orWhereTvNull($tv)
 * @method static UserBuilder whereTvNotNull($tv)
 * @method static UserBuilder orWhereTvNotNull($tv)
 * @method static UserBuilder whereAnyTv(array $conditions)
 * @method static UserBuilder whereAllTv(array $conditions)
 * @method static UserBuilder whereTvGroup(\Closure $callback)
 * @method static UserBuilder orWhereTvGroup(\Closure $callback)
 * @method static UserBuilder orderByTv($tv, string $direction = 'asc', ?string $cast = null)
 * @method static UserBuilder groupByTv($tv, ?string $cast = null, ?string $as = null)
 * @method static UserBuilder withTv($tvs = '*')
 *
 * @mixin \Eloquent
 */
class User extends Eloquent\Model
{
    use Traits\Models\ManagerActions,
        Traits\Models\HasTvAttributes;

	public $timestamps = false;

	protected $hidden = [
		'password',
        'cachepwd',
        'verified_key',
	];

	protected $fillable = [
		'username',
		'password',
		'cachepwd',
		'verified_key',
		'refresh_token',
		'access_token',
		'valid_to'
	];

    public function attributes()
    {
        return $this->hasOne(UserAttribute::class,'internalKey','id');
    }

    public function memberGroups()
    {
        return $this->hasMany(MemberGroup::class,'member','id');
    }

    public function settings()
    {
        return $this->hasMany(UserSetting::class,'user','id');
    }

    public function values()
    {
        return $this->hasMany(UserValue::class,'userid','id');
    }

    /**
     * Create a custom Eloquent query builder with TV support.
     *
     * @param \Illuminate\Database\Query\Builder $query
     * @return UserBuilder
     */
    public function newEloquentBuilder($query)
    {
        return new UserBuilder($query);
    }

    protected function tvValueModelClass(): string
    {
        return UserValue::class;
    }

    protected function tvOwnerColumn(): string
    {
        return 'userid';
    }

    /**
     * TV пользователя привязаны к его роли (user_attributes.role).
     *
     * @return array<int, int>
     */
    protected function tvBoundTvIds(): array
    {
        $id = $this->getKey();

        if ($id === null || $id === '') {
            return [];
        }

        $role = UserAttribute::on($this->getConnectionName())
            ->where('internalKey', $id)
            ->value('role');

        if (!$role) {
            return [];
        }

        return TvRegistry::roleIdToTvIds($this->getConnectionName())[(int) $role] ?? [];
    }

    public function delete()
    {
        $this->memberGroups()->delete();
        $this->attributes()->delete();
        $this->settings()->delete();

        return parent::delete();
    }
}
