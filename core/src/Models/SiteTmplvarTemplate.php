<?php namespace EvolutionCMS\Models;

use EvolutionCMS\Services\TvRegistry;
use Illuminate\Database\Eloquent;

/**
 * EvolutionCMS\Models\SiteTmplvarTemplate
 *
 * @property int $tmplvarid
 * @property int $templateid
 * @property int $rank
 *
 * @mixin \Eloquent
 */
class SiteTmplvarTemplate extends Eloquent\Model
{
	public $incrementing = false;
	public $timestamps = false;

	protected $casts = [
		'tmplvarid' => 'int',
		'templateid' => 'int',
		'rank' => 'int'
	];

	protected $fillable = [
	    'tmplvarid',
        'templateid',
		'rank'
	];

    public function tmplvar()
    {
        return $this->belongsTo(SiteTmplvar::class, 'tmplvarid','id');
    }

    protected static function booted()
    {
        static::saved(fn () => TvRegistry::flush());
        static::deleted(fn () => TvRegistry::flush());
    }
}
