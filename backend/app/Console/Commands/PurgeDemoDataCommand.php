<?php

namespace App\Console\Commands;

use App\Models\Admin;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

class PurgeDemoDataCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'demo:purge {--force : Run without asking (required outside local)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Delete all marketplace data (customers, sellers, catalog, orders and their files), keeping admins and shop settings';

    /**
     * Everything customers, sellers and the marketplace produce. Kept: migrations, admins with their roles,
     * branding, fee schedules, helpdesk settings and CMS pages. A table added later is never touched until it is
     * listed here.
     */
    protected const TABLES = [
        // Children before the rows they point at, so the order is safe even with foreign keys enforced
        'support_ticket_reads', 'support_ticket_messages', 'support_tickets',
        'catalog_import_entries', 'catalog_import_links', 'catalog_import_runs',
        'customer_refund_items', 'customer_refunds', 'return_request_items', 'return_requests', 'platform_losses',
        'courier_claims', 'rto_intake_reports', 'undelivered_items', 'shipment_events', 'shipment_items', 'shipments',
        'seller_ledger_entries', 'seller_payouts', 'seller_payout_batches', 'seller_order_settlements',
        'order_item_fee_snapshots', 'order_status_histories', 'coupon_redemptions', 'order_items', 'seller_orders', 'orders',
        'checkout_intents', 'cart_items', 'carts',
        'product_reviews', 'review_summaries', 'search_documents', 'product_offers', 'product_images', 'listings',
        'product_variants', 'products', 'vertical_attributes', 'verticals', 'categories', 'brands',
        'seller_documents', 'seller_shipping_profiles', 'seller_invoice_sequences', 'seller_profiles',
        'customer_addresses', 'passkeys', 'customer_welcome_tokens', 'password_reset_tokens', 'sessions', 'users',
        'cache', 'cache_locks', 'jobs', 'job_batches', 'failed_jobs', 'admin_activity_logs',
    ];

    /**
     * Upload folders that only hold such data. Branding, CMS media and the product placeholder stay.
     */
    protected const PUBLIC_FOLDERS = ['product-images', 'seller-logos', 'seller-banners', 'brand-logos'];

    protected const PRIVATE_FOLDERS = ['kyc-documents', 'seller-documents', 'return_photos', 'rto_photos', 'shipping_labels', 'support_attachments', 'livewire-tmp'];

    /**
     * Execute the console command.
     */
    public function handle(): int
    {
        if (! config('app.demo_purge_enabled')) {
            $this->error('demo:purge is switched off and nothing was deleted. It only runs with DEMO_PURGE_ENABLED=true in .env; never set that on the live site.');

            return self::FAILURE;
        }

        $realActivity = $this->realActivity();
        if ($realActivity !== null) {
            $this->error("demo:purge refused and nothing was deleted: this shop has {$realActivity}, so its data is not demo data.");

            return self::FAILURE;
        }

        if (! app()->isLocal() && ! $this->option('force')) {
            $this->error('Outside the local environment this needs --force.');

            return self::FAILURE;
        }

        $tables = array_values(array_filter(self::TABLES, fn (string $table) => Schema::hasTable($table)));
        $counts = collect($tables)->mapWithKeys(fn (string $table) => [$table => DB::table($table)->count()])->filter();

        if ($counts->isEmpty()) {
            $this->info('No marketplace data to delete.');

            return self::SUCCESS;
        }

        $this->table(['Table', 'Rows'], $counts->map(fn ($n, $table) => [$table, $n])->values()->all());

        if (! $this->option('force') && ! $this->confirm('Delete all of these rows and their uploaded files? Admins, branding, fees, helpdesk settings and CMS pages are kept.')) {
            return self::SUCCESS;
        }

        Schema::withoutForeignKeyConstraints(function () use ($tables) {
            foreach ($tables as $table) {
                DB::table($table)->truncate();
            }

            // Role assignments of the deleted customers and sellers (admins keep theirs)
            DB::table('model_has_roles')->where('model_type', '!=', Admin::class)->delete();
            DB::table('model_has_permissions')->where('model_type', '!=', Admin::class)->delete();
        });

        foreach (self::PUBLIC_FOLDERS as $folder) {
            Storage::disk('public')->deleteDirectory($folder);
        }
        foreach (self::PRIVATE_FOLDERS as $folder) {
            Storage::disk('local')->deleteDirectory($folder);
        }

        $this->info('Deleted '.number_format($counts->sum()).' rows from '.$counts->count().' tables, and their uploaded files.');

        return self::SUCCESS;
    }

    /**
     * Proof that real customers have used this shop: money taken by a live payment gateway, or a package
     * booked with a real courier. Either one blocks the purge whatever the switch says.
     */
    private function realActivity(): ?string
    {
        if (Schema::hasTable('payments')
            && DB::table('payments')->where('mode', 'live')->whereNotNull('captured_at')->exists()) {
            return 'payments captured in live mode';
        }

        if (Schema::hasTable('shipments')
            && DB::table('shipments')->whereNotIn('provider', ['fake', 'manual'])->whereNotNull('awb')->exists()) {
            return 'packages booked with a courier';
        }

        return null;
    }
}
