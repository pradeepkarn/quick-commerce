<?php

use App\Models\Product;
use Illuminate\Database\Migrations\Migration;

/**
 * A paused product (all offers switched off by the seller) used to be flagged "Needs Update: no valid active
 * variants". Pausing no longer counts as a fault, so clear the flag where that was the only reason. Products with any
 * other issue are left exactly as they are.
 */
return new class extends Migration
{
    public function up(): void
    {
        Product::query()
            ->where('needs_update', true)
            ->get()
            ->filter(fn (Product $product) => collect($product->needs_update_reason ?? [])->pluck('code')->unique()->values()->all() === ['no_active_variants'])
            ->each(function (Product $product) {
                if ($product->variantIssues() === []) {
                    $product->update(['needs_update' => false, 'needs_update_reason' => null]);
                }
            });
    }

    public function down(): void
    {
        // Nothing to undo: the flag is worked out again whenever the product's offers change
    }
};
