<?php

namespace App\CatalogImport\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * Remembers which local record a source record became.
 *
 * @property string $source
 * @property string $external_type
 * @property string $external_id
 * @property string $local_type
 * @property int $local_id
 * @property int|null $created_by_run_id
 */
class CatalogImportLink extends Model
{
    protected $guarded = ['id'];
}
