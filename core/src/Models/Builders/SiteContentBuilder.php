<?php namespace EvolutionCMS\Models\Builders;

use EvolutionCMS\Models\SiteTmplvarContentvalue;
use EvolutionCMS\Services\TvRegistry;

/**
 * Query builder for SiteContent with template variable support.
 *
 * TV документов привязаны к шаблону (site_tmplvar_templates) и хранятся
 * в site_tmplvar_contentvalues. Вся логика фильтров, сортировки,
 * группировки и загрузки живёт в {@see TvBuilder}.
 */
class SiteContentBuilder extends TvBuilder
{
    protected function tvValueModelClass(): string
    {
        return SiteTmplvarContentvalue::class;
    }

    protected function tvOwnerColumn(): string
    {
        return 'contentid';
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
