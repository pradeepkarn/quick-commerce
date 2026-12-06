<?php

use App\Billing\Enums\SubscriptionStatus;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Enums\SellerStatus;
use App\Models\SellerProfile;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('Merchant Plans')] class extends Component {
    use WithPagination;

    #[Url]
    public string $search = '';

    #[Url]
    public string $status = '';

    #[Url]
    public string $plan = '';

    public function updated(): void
    {
        $this->resetPage();
    }

    /** @return Collection<int, Plan> */
    #[Computed]
    public function plans(): Collection
    {
        return Plan::query()->orderBy('sort_order')->get();
    }

    /** @return LengthAwarePaginator<int, SellerProfile> */
    #[Computed]
    public function merchants(): LengthAwarePaginator
    {
        $current = fn ($q) => $q->whereNull('ended_at');

        return SellerProfile::query()
            ->whereIn('status', [SellerStatus::Approved, SellerStatus::Suspended])
            ->with(['subscriptions' => $current])
            ->when(trim($this->search) !== '', fn (Builder $q) => $q->where('store_name', 'like', '%'.trim($this->search).'%'))
            ->when($this->status === 'none', fn (Builder $q) => $q->whereDoesntHave('subscriptions', $current))
            ->when($this->status !== '' && $this->status !== 'none', fn (Builder $q) => $q->whereHas('subscriptions', fn ($s) => $current($s)->where('status', $this->status)))
            ->when($this->plan !== '', fn (Builder $q) => $q->whereHas('subscriptions', fn ($s) => $current($s)->where('plan_id', (int) $this->plan)))
            ->orderBy('store_name')
            ->paginate(25);
    }
}; ?>

<div class="max-w-5xl space-y-6">
    @include('partials.admin-billing-nav')

    <div>
        <h1 class="text-2xl font-bold">Merchant plans</h1>
        <p class="text-sm text-zinc-500">Approved merchants, their plan and where their trial or paid month stands.</p>
    </div>

    <div class="flex flex-wrap gap-3">
        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Search business name" class="h-10 w-64 rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-600 dark:bg-zinc-900">
        <select wire:model.live="status" class="h-10 rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-600 dark:bg-zinc-900" aria-label="Status">
            <option value="">Any status</option>
            @foreach (SubscriptionStatus::cases() as $s)
                <option value="{{ $s->value }}">{{ $s->label() }}</option>
            @endforeach
            <option value="none">No plan</option>
        </select>
        <select wire:model.live="plan" class="h-10 rounded-lg border border-zinc-300 px-3 text-sm dark:border-zinc-600 dark:bg-zinc-900" aria-label="Plan">
            <option value="">Any plan</option>
            @foreach ($this->plans as $p)
                <option value="{{ $p->id }}">{{ $p->name }}</option>
            @endforeach
        </select>
    </div>

    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
        <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
            <thead class="bg-zinc-50 text-left text-xs uppercase text-zinc-500 dark:bg-zinc-800/60">
                <tr>
                    <th class="px-4 py-3">Merchant</th>
                    <th class="px-4 py-3">Plan</th>
                    <th class="px-4 py-3">Status</th>
                    <th class="px-4 py-3">Trial ends / paid until</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($this->merchants as $merchant)
                    @php($sub = $merchant->subscriptions->first())
                    <tr wire:key="m-{{ $merchant->id }}">
                        <td class="px-4 py-3 font-medium">{{ $merchant->store_name }}</td>
                        <td class="px-4 py-3">{{ $sub?->planName() ?? '—' }}</td>
                        <td class="px-4 py-3">
                            @if ($sub)
                                <span class="rounded px-2 py-0.5 text-xs {{ $sub->status->isServing() ? 'bg-green-100 text-green-800' : 'bg-red-100 text-red-800' }}">{{ $sub->status->label() }}</span>
                            @else
                                <span class="rounded bg-zinc-100 px-2 py-0.5 text-xs text-zinc-700">No plan</span>
                            @endif
                        </td>
                        <td class="px-4 py-3">{{ $sub?->trial_ends_at?->timezone('Asia/Kolkata')->format('j M Y') ?? $sub?->current_period_end?->timezone('Asia/Kolkata')->format('j M Y') ?? '—' }}</td>
                        <td class="px-4 py-3 text-right"><flux:button size="sm" :href="route('admin.billing.subscriptions.show', $merchant)" wire:navigate>Open</flux:button></td>
                    </tr>
                @empty
                    <tr><td colspan="5" class="px-4 py-6 text-center text-zinc-500">No merchants match.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->merchants->links() }}
</div>
