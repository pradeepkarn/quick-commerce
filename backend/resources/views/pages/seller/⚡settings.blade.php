<?php

use App\Models\SellerProfile;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * Where payouts go. The bank account is one of the business details an admin unlocks for a change
 * (docs/prompts/seller-snapshot.md); the change itself is made on Store profile, with the other details.
 */
new #[Layout('layouts.seller')] #[Title('Seller Settings')] class extends Component {
    public function mount(): void
    {
        /** @var User $user */
        $user = Auth::user();

        if (! $user->sellerProfile) {
            $this->redirect(route('seller.apply'), navigate: true);
        }
    }

    #[Computed]
    public function profile(): SellerProfile
    {
        /** @var User $user */
        $user = Auth::user();

        /** @var SellerProfile */
        return $user->sellerProfile;
    }
}; ?>

<div class="space-y-6">
    @php
        $p = $this->profile;
        $account = (string) $p->bank_account_number;
    @endphp
    <div>
        <h2 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Bank & Payout Settings</h2>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">The bank account where your sales payouts are paid.</p>
    </div>

    <div class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <dl class="grid grid-cols-1 gap-4 text-sm sm:grid-cols-3" data-test="bank-details">
            <div>
                <dt class="text-xs text-zinc-500 dark:text-zinc-400">Account holder</dt>
                <dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $p->bank_account_holder ?: '—' }}</dd>
            </div>
            <div>
                <dt class="text-xs text-zinc-500 dark:text-zinc-400">Account number</dt>
                <dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $account !== '' ? '•••• '.substr($account, -4) : '—' }}</dd>
            </div>
            <div>
                <dt class="text-xs text-zinc-500 dark:text-zinc-400">IFSC</dt>
                <dd class="mt-1 font-medium text-zinc-900 dark:text-white">{{ $p->ifsc ?: '—' }}</dd>
            </div>
        </dl>

        @unless ($p->isBankVerified())
            <p class="mt-4 rounded-lg border border-amber-200 bg-amber-50 p-3 text-xs text-amber-900 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200" data-test="bank-pending-check">
                Your bank account changed on @datetime($p->bank_updated_at). Payouts wait until our team has checked the new account. Your store stays open meanwhile.
            </p>
        @endunless

        <div class="mt-5 border-t border-zinc-100 pt-4 text-xs text-zinc-600 dark:border-zinc-800 dark:text-zinc-300">
            @if ($p->canEditBusinessDetails())
                <p data-test="bank-edit-unlocked">Your business details are unlocked for a change. <a href="{{ route('seller.profile') }}#business-details" wire:navigate class="font-semibold text-zinc-900 underline dark:text-white">Change your bank account on Store profile</a>.</p>
            @else
                <p data-test="bank-edit-locked">To change your bank account, contact support. They unlock your business details for one change, and you then make it on Store profile.</p>
            @endif
        </div>
    </div>
    {{-- Support sign-in (docs/prompts/support-sign-in.md): only once a Super Admin put the account on the allow-list --}}
    @if (auth()->user()?->support_allowed_at !== null)
        <div class="rounded-2xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
            <livewire:support-access />
        </div>
    @endif
</div>
