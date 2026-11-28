<?php

use App\Orders\Exports\GstHsnReport;
use App\Orders\Exports\GstSalesReport;
use App\Orders\Exports\OrdersReport;
use App\Orders\Exports\TcsReport;
use App\Returns\Exports\ReturnsReport;
use App\Returns\Exports\RtoReport;
use App\Settlements\Exports\LedgerReport;
use App\Settlements\Exports\PayoutsReport;
use App\Settlements\Exports\SettlementsReport;

return [
    /*
    |--------------------------------------------------------------------------
    | Reports
    |--------------------------------------------------------------------------
    |
    | Report key => class implementing App\Exports\Contracts\ExportReport. Each
    | class lives in the module that owns its data (docs/prompts/exports.md).
    | The key is stored on the exports row, so never rename one.
    |
    */
    'reports' => [
        'settlements' => SettlementsReport::class,
        'payouts' => PayoutsReport::class,
        'ledger' => LedgerReport::class,
        'orders' => OrdersReport::class,
        'returns' => ReturnsReport::class,
        'rto' => RtoReport::class,
        'gst_sales' => GstSalesReport::class,
        'gst_hsn' => GstHsnReport::class,
        'tcs' => TcsReport::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | Limits
    |--------------------------------------------------------------------------
    |
    | Exports one seller may have queued or running at once, the longest date
    | range, the most rows in one file, and how long a finished file is kept.
    |
    */
    'max_active' => 3,

    'max_days' => 366,

    'max_rows' => 200_000,

    'retention_days' => 30,

    // An identical request within this many minutes opens the existing export
    'reuse_minutes' => 10,

    // A running export older than this is treated as killed and marked failed
    'stuck_after_minutes' => 60,

    'chunk_size' => 500,

    'disk' => 'local',

    /*
    |--------------------------------------------------------------------------
    | GST TCS (section 52)
    |--------------------------------------------------------------------------
    |
    | The marketplace's own GSTIN, printed on the TCS report so sellers can
    | match their GSTR-8 credits, and the TCS rate in percent: 0.5 since
    | 10 July 2024 (0.25% CGST + 0.25% SGST, or 0.5% IGST).
    |
    */
    'operator_gstin' => env('MARKETPLACE_GSTIN'),

    'tcs_rate_percent' => 0.5,
];
