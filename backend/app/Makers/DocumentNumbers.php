<?php

namespace App\Makers;

use Illuminate\Support\Facades\DB;

/**
 * Running numbers for maker documents, one series per kind and year (docs/prompts/artisan-makers.md, A3): MPO (purchase
 * order), PV (purchase voucher), DN (debit note for a purchase return). Call inside a transaction.
 */
class DocumentNumbers
{
    public static function next(string $kind): string
    {
        $year = (int) now()->format('Y');

        $row = DB::table('maker_document_sequences')->where('kind', $kind)->where('year', $year)->lockForUpdate()->first();
        if ($row === null) {
            DB::table('maker_document_sequences')->insert(['kind' => $kind, 'year' => $year, 'last' => 1]);
            $next = 1;
        } else {
            $next = (int) $row->last + 1;
            DB::table('maker_document_sequences')->where('kind', $kind)->where('year', $year)->update(['last' => $next]);
        }

        return sprintf('%s-%d-%04d', $kind, $year, $next);
    }
}
