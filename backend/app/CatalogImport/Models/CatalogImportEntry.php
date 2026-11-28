<?php

namespace App\CatalogImport\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $run_id
 * @property string $external_type
 * @property string $external_id
 * @property string $action created | updated | unchanged | skipped | warning | error
 * @property string|null $local_type
 * @property int|null $local_id
 * @property string|null $message
 */
class CatalogImportEntry extends Model
{
    protected $guarded = ['id'];
}
