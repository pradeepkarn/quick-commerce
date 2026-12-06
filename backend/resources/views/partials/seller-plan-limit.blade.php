{{-- Over the merchant's plan (App\Billing\Exceptions\PlanLimitReached): say so, with the way to upgrade --}}
@error('plan')
    <div role="alert" class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-amber-300 bg-amber-50 px-4 py-3 text-sm text-amber-900 dark:border-amber-700 dark:bg-amber-950/40 dark:text-amber-200">
        <span>{{ $message }}</span>
        @if (Route::has('seller.billing'))
            <a href="{{ route('seller.billing') }}" wire:navigate class="font-semibold underline">See plans</a>
        @endif
    </div>
@enderror
