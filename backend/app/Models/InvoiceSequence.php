<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * The last invoice number used in a series (one supplier) and financial year, for app order invoices.
 *
 * @property int $id
 * @property string $series
 * @property string $financial_year
 * @property int $last_sequence
 */
class InvoiceSequence extends Model
{
    protected $guarded = [];
}
