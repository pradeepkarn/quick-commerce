<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A live product whose creator edits it stays approved and on sale while the edit waits for QC: edit_pending marks
 * the waiting edit (pending_changes and pending photos), and edit_rejected_reason tells the seller why QC turned an
 * edit down without taking the live product off sale.
 *
 * Products an earlier version took off sale for an edit (QC pending with pending changes or pending photos) are put
 * back on sale with their edit still waiting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->boolean('edit_pending')->default(false)->after('pending_changes');
            $table->string('edit_rejected_reason', 1000)->nullable()->after('edit_pending');
        });

        $withPendingPhotos = DB::table('product_images')
            ->whereIn('status', ['pending_add', 'pending_remove'])
            ->pluck('product_id');

        DB::table('products')
            ->where('qc_status', 'qc_pending')
            ->where(fn ($q) => $q->whereNotNull('pending_changes')->orWhereIn('id', $withPendingPhotos))
            ->update(['qc_status' => 'approved', 'edit_pending' => true]);
    }

    public function down(): void
    {
        DB::table('products')->where('edit_pending', true)->update(['qc_status' => 'qc_pending']);

        Schema::table('products', function (Blueprint $table) {
            $table->dropColumn(['edit_pending', 'edit_rejected_reason']);
        });
    }
};
