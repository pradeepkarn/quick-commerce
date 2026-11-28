{{--
    The promoted coupon (Admin → Coupons → "Show on the store"): a slim bar at the top of store pages with its message
    and code, a copy button and a close button (remembered on this device for this code). Shown only while coupons
    are switched on and the coupon can be used.
--}}
@php
    $coupon = config('coupons.enabled', false) ? \App\Coupons\Models\Coupon::featuredNow() : null;
@endphp

@if ($coupon)
    <div x-data="{
            code: @js($coupon->code),
            hidden: (() => { try { return localStorage.getItem('kh-promo-closed') === @js($coupon->code) } catch (e) { return false } })(),
            copied: false,
            copy() {
                navigator.clipboard?.writeText(this.code).catch(() => {});
                this.copied = true;
                setTimeout(() => (this.copied = false), 1800);
            },
            close() {
                this.hidden = true;
                try { localStorage.setItem('kh-promo-closed', this.code) } catch (e) {}
            },
         }"
         x-show="! hidden" x-cloak
         class="relative bg-gradient-to-r from-amber-500 via-amber-400 to-amber-500 text-zinc-950" data-test="coupon-promo-bar" role="region" aria-label="Offer">
        <div class="mx-auto flex max-w-7xl flex-wrap items-center justify-center gap-x-3 gap-y-1 px-10 py-1.5 text-center text-xs font-semibold sm:text-sm">
            <span>{{ $coupon->storeMessage() }}</span>
            <button type="button" @click="copy()" class="inline-flex items-center gap-1 rounded-md border border-dashed border-zinc-900/60 bg-white/70 px-2 py-0.5 font-mono font-bold tracking-wider hover:bg-white" :aria-label="'Copy the code ' + code">
                <span>{{ $coupon->code }}</span>
                <span class="font-sans text-[10px] font-semibold" x-text="copied ? 'Copied' : 'Copy'">Copy</span>
            </button>
            <span class="hidden text-[11px] font-medium sm:inline">Use it at checkout</span>
        </div>
        <button type="button" @click="close()" class="absolute right-2 top-1/2 -translate-y-1/2 rounded p-1 hover:bg-white/40" aria-label="Close the offer">
            <svg class="size-4" fill="none" viewBox="0 0 24 24" stroke-width="2.2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
        </button>
    </div>
@endif
