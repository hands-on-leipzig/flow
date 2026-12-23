<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Schema;

/**
 * Catalog rows of the finale (finale = 1) are invisible to regular events.
 * Only the finale reads them, with withoutGlobalScope(self::FINALE_SCOPE).
 *
 * Until the migration has run on a database, the column is missing there and nothing is filtered.
 */
trait ExcludesFinaleCatalog
{
    public const FINALE_SCOPE = 'regular_events_only';

    protected static function bootExcludesFinaleCatalog(): void
    {
        static::addGlobalScope(self::FINALE_SCOPE, function (Builder $query) {
            $model = $query->getModel();
            if (Schema::connection($model->getConnectionName())->hasColumn($model->getTable(), 'finale')) {
                $query->where($model->qualifyColumn('finale'), false);
            }
        });
    }
}
