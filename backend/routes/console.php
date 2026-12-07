<?php

use App\Catalog\PhotoRead\PackReadService;
use App\Catalog\Services\DeclarationService;
use App\Support\SchedulerHeartbeat;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

// Lets admin see that the server's cron job is running (Payment Settings)
Schedule::call(fn () => SchedulerHeartbeat::beat())
    ->everyMinute()
    ->name('scheduler-heartbeat');

// Online orders left unpaid are cancelled and their stock released (also checked when the customer opens the order)
Schedule::command('payments:expire-unpaid')
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Refunds sent to the payment gateway whose webhook was missed
Schedule::command('payments:sync-refunds')
    ->hourly()
    ->withoutOverlapping();

// Hold, then capture: held payments of packed orders (or due) captured, holds of cancelled orders released
Schedule::command('payments:capture-held')
    ->hourly()
    ->withoutOverlapping();

// Yesterday's payments checked against the gateway's records (Admin → Payments)
Schedule::command('payments:reconcile')
    ->dailyAt('06:30')
    ->timezone((string) config('app.display_timezone', 'Asia/Kolkata'));

// Merchant subscriptions: trials and unpaid months end, grace periods run out, reminders go out
Schedule::command('billing:sweep')->hourly()->withoutOverlapping();

// Merchant subscriptions: fix anything a missed Razorpay webhook left behind (docs/prompts/saas-billing.md)
Schedule::command('billing:reconcile')
    ->dailyAt('06:45')
    ->timezone((string) config('app.display_timezone', 'Asia/Kolkata'))
    ->withoutOverlapping();

// Khilauna's GST tax invoices to sellers for last month's fees (docs/prompts/fee-invoices.md)
Schedule::command('settlements:fee-invoices --apply')
    ->monthlyOn(1, '03:15')
    ->timezone((string) config('app.display_timezone', 'Asia/Kolkata'))
    ->withoutOverlapping();

// Settlement pricing (docs/prompts/settlement-pricing.md): customer prices follow what each seller gets; nothing until live
Schedule::command('pricing:refresh-prices')
    ->dailyAt('04:30')
    ->timezone((string) config('app.display_timezone', 'Asia/Kolkata'))
    ->withoutOverlapping();

// Accounts never verified and never used for a week (what sign-up bots leave behind)
Schedule::command('users:prune-unverified')->dailyAt('03:30')->withoutOverlapping();

// Once the declarations rule is enforced, undeclared listings drop out of stored buy boxes
Schedule::command('catalog:refresh-buy-box')
    ->dailyAt('00:15')
    ->when(fn () => app(DeclarationService::class)->enforced());

$displayTimezone = (string) config('app.display_timezone', 'Asia/Kolkata');

Schedule::command('settlements:release')
    ->dailyAt('00:05')
    ->timezone($displayTimezone);

// Delivered app orders whose settlement or invoices failed at delivery (for example, no fee schedule then)
Schedule::command('settlements:settle-app-orders')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('settlements:payout-batch')
    ->weeklyOn(3, '06:00') // Wednesday morning in local timezone
    ->timezone($displayTimezone);

Schedule::command('content:publish-scheduled')
    ->everyMinute();

// Upload jobs resize new product photos; this catches any that failed or ran without a queue worker
Schedule::command('images:resize-products', ['--limit' => 200])
    ->everyFiveMinutes()
    ->withoutOverlapping();

// Smaller copies of banner and tile images; uploads make them at once, this backfills older images
Schedule::command('images:resize-content')
    ->hourly()
    ->withoutOverlapping();

Schedule::command('helpdesk:remind-sellers')
    ->hourly();

Schedule::command('helpdesk:resolve-unanswered')
    ->dailyAt('02:30')
    ->timezone($displayTimezone);

Schedule::command('helpdesk:close-resolved')
    ->dailyAt('03:00')
    ->timezone($displayTimezone);

// Export files are kept for exports.retention_days; also fails exports whose job was killed mid-build
Schedule::command('exports:prune')
    ->dailyAt('03:30')
    ->timezone($displayTimezone);

// Snap to add: pack photos read but never turned into a product are deleted after a week
Artisan::command('pack-reads:prune', function (PackReadService $reads) {
    $this->info('Pruned photos of '.$reads->pruneUnused().' unused pack reads.');
})->purpose('Delete photos of pack reads that never became a product');

Schedule::command('pack-reads:prune')
    ->daily()
    ->withoutOverlapping();
