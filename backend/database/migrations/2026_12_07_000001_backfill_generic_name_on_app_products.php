<?php

use App\Enums\ProductQcStatus;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        $verticalNames = DB::table('verticals')->pluck('name', 'id');

        DB::table('products')
            ->select(['id', 'vertical_id'])
            ->whereNotNull('created_by')
            ->where('qc_status', ProductQcStatus::QcPending->value)
            ->where(function ($q): void {
                $q->whereNull('generic_name')->orWhereRaw("TRIM(generic_name) = ''");
            })
            ->orderBy('id')
            ->chunkById(200, function ($rows) use ($verticalNames): void {
                foreach ($rows as $row) {
                    $name = $verticalNames->get($row->vertical_id);
                    if (is_string($name) && trim($name) !== '') {
                        DB::table('products')->where('id', $row->id)->update(['generic_name' => $name]);
                    }
                }
            });
    }

    public function down(): void
    {
        // Data backfill only; do not wipe generic_name on rollback.
    }
};
