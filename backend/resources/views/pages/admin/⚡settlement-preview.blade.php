<?php

namespace App\Livewire\Admin;

use App\Support\AdminPermissions;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

/*
 * Settlement pricing F1 (docs/prompts/settlement-pricing.md): the owner tries the seller calculator before sellers see it.
 */
new #[Layout('layouts.admin')] #[Title('Settlement Pricing Preview')] class extends Component {
    public function mount(): void
    {
        $this->authorize(AdminPermissions::FEES_VIEW);
    }
}; ?>

<div class="space-y-4">
    <div>
        <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Settlement Pricing Preview</h1>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            What sellers will see: they type what they want in the bank and their box, and get the customer price with free delivery.
            Fees and the shipping rate come from the current Fee Schedule (sellers pay that flat rate; the courier costs below are internal and only shown here).
            Sellers {{ config('pricing.enabled') ? 'can see it now on their Fee Calculator page' : 'do not see it yet (switch: PRICING_SETTLEMENT_ENABLED)' }}. Nothing changes prices or payouts yet.
        </p>
    </div>
    <livewire:settlement-calculator mode="admin" />
</div>
