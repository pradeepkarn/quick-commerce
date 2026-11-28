<?php

namespace App\Settlements\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $financial_year
 * @property int $last_sequence
 */
class FeeInvoiceSequence extends Model
{
    /**
     * @var list<string>
     */
    protected $fillable = ['financial_year', 'last_sequence'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['last_sequence' => 'integer'];
    }
}
