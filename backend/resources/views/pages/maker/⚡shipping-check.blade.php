<?php

namespace App\Livewire\Maker;

use App\Makers\Http\EnsureMakerSignedIn;
use App\Makers\MakerText;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Settlement pricing F1 (docs/prompts/settlement-pricing.md): the artisan types a packed box and sees what sending it
 * costs, so they pack small. Shows numbers only.
 */
new #[Layout('layouts.maker')] class extends Component {
    public function mount(): void
    {
        abort_if(EnsureMakerSignedIn::current() === null, 403);
    }
}; ?>

@php
    $t = fn (string $key) => MakerText::t($key);
@endphp
<div class="space-y-5" data-test="maker-shipping-check">
    <div>
        <p class="mt-2 text-base text-zinc-600 dark:text-zinc-400">{{ $t('ship_check_intro') }}</p>
    </div>
    <livewire:settlement-calculator mode="maker" :lang="MakerText::lang()" />
</div>
