<?php

use App\Billing\Models\BillingSetting;
use App\Billing\Models\MerchantSubscription;
use App\Billing\Models\Plan;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin')] #[Title('Plans')] class extends Component {
    public ?int $editingId = null;

    public bool $showForm = false;

    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(): void
    {
        $this->resetForm();
    }

    /** @return Collection<int, Plan> */
    #[Computed]
    public function plans(): Collection
    {
        return Plan::query()->orderBy('sort_order')->orderBy('id')->get();
    }

    /** @return array<int, int> plan id => merchants currently on it */
    #[Computed]
    public function subscriberCounts(): array
    {
        return MerchantSubscription::query()->whereNull('ended_at')->selectRaw('plan_id, count(*) as c')->groupBy('plan_id')->pluck('c', 'plan_id')
            ->map(fn ($c) => (int) $c)->all();
    }

    #[Computed]
    public function trialPlanId(): ?int
    {
        return BillingSetting::current()->trial_plan_id;
    }

    public function create(): void
    {
        $this->authorizeManage();
        $this->resetForm();
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $this->authorizeManage();
        $plan = Plan::query()->findOrFail($id);
        $this->editingId = $plan->id;
        $this->form = [
            'code' => $plan->code,
            'name' => $plan->name,
            'description' => (string) $plan->description,
            'price_rupees' => number_format($plan->monthly_price_paise / 100, 2, '.', ''),
            'commission_percent' => $plan->commission_bps === null ? '' : rtrim(rtrim(number_format($plan->commission_bps / 100, 2, '.', ''), '0'), '.'),
            'max_stores' => (string) ($plan->max_stores ?? ''),
            'max_listings_per_store' => (string) ($plan->max_listings_per_store ?? ''),
            'max_staff' => (string) ($plan->max_staff ?? ''),
            'max_riders' => (string) ($plan->max_riders ?? ''),
            'is_public' => $plan->is_public,
            'is_active' => $plan->is_active,
            'sort_order' => (string) $plan->sort_order,
        ];
        $this->showForm = true;
    }

    public function cancel(): void
    {
        $this->resetForm();
    }

    public function save(): void
    {
        $this->authorizeManage();
        $limit = ['nullable', 'integer', 'min:0', 'max:1000000'];
        $data = $this->validate([
            'form.code' => ['required', 'string', 'max:40', 'regex:/^[a-z0-9-]+$/', Rule::unique('plans', 'code')->ignore($this->editingId)],
            'form.name' => ['required', 'string', 'max:80'],
            'form.description' => ['nullable', 'string', 'max:500'],
            'form.price_rupees' => ['required', 'numeric', 'min:0', 'max:100000'],
            'form.commission_percent' => ['nullable', 'numeric', 'min:0', 'max:50'],
            'form.max_stores' => $limit,
            'form.max_listings_per_store' => $limit,
            'form.max_staff' => $limit,
            'form.max_riders' => $limit,
            'form.is_public' => ['boolean'],
            'form.is_active' => ['boolean'],
            'form.sort_order' => ['nullable', 'integer', 'min:0', 'max:1000'],
        ], [
            'form.code.regex' => 'Use lowercase letters, numbers and dashes.',
        ])['form'];

        $blankToNull = fn ($v) => $v === '' || $v === null ? null : (int) $v;
        $values = [
            'code' => $data['code'],
            'name' => trim($data['name']),
            'description' => trim((string) ($data['description'] ?? '')) ?: null,
            'monthly_price_paise' => (int) round(((float) $data['price_rupees']) * 100),
            'commission_bps' => ($data['commission_percent'] ?? '') === '' || $data['commission_percent'] === null ? null : (int) round(((float) $data['commission_percent']) * 100),
            'max_stores' => $blankToNull($data['max_stores'] ?? null),
            'max_listings_per_store' => $blankToNull($data['max_listings_per_store'] ?? null),
            'max_staff' => $blankToNull($data['max_staff'] ?? null),
            'max_riders' => $blankToNull($data['max_riders'] ?? null),
            'is_public' => (bool) ($data['is_public'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? false),
            'sort_order' => (int) ($data['sort_order'] ?? 0),
        ];

        if ($this->editingId !== null) {
            $plan = Plan::query()->findOrFail($this->editingId);
            if (! $values['is_active'] && $plan->id === $this->trialPlanId) {
                $this->addError('form.is_active', 'This plan is used for free trials. Choose another trial plan in Billing settings first.');

                return;
            }
            $plan->update($values);
            AdminActivityLogger::log('billing.plan.updated', $plan, $plan->getChanges());
            session()->flash('plans_status', "Plan \"{$plan->name}\" saved. Merchants already on it keep their current price and limits until you move them.");
        } else {
            $plan = Plan::query()->create($values);
            AdminActivityLogger::log('billing.plan.created', $plan, $values);
            session()->flash('plans_status', "Plan \"{$plan->name}\" created.");
        }

        $this->resetForm();
        unset($this->plans);
    }

    private function resetForm(): void
    {
        $this->editingId = null;
        $this->showForm = false;
        $this->resetErrorBag();
        $this->form = [
            'code' => '', 'name' => '', 'description' => '', 'price_rupees' => '', 'commission_percent' => '',
            'max_stores' => '', 'max_listings_per_store' => '', 'max_staff' => '', 'max_riders' => '',
            'is_public' => true, 'is_active' => true, 'sort_order' => '0',
        ];
    }

    private function authorizeManage(): void
    {
        abort_unless(auth('admin')->user()?->can(AdminPermissions::BILLING_PLANS_MANAGE), 403);
    }
}; ?>

<div class="max-w-5xl space-y-6">
    @include('partials.admin-billing-nav')

    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <h1 class="text-2xl font-bold">Plans</h1>
            <p class="text-sm text-zinc-500">Monthly plans for merchants. Prices are before 18% GST. A blank limit means unlimited.</p>
        </div>
        @unless ($showForm)
            <flux:button variant="primary" wire:click="create">New plan</flux:button>
        @endunless
    </div>

    @if (session('plans_status'))
        <p role="status" class="rounded-lg bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950/40 dark:text-green-200">{{ session('plans_status') }}</p>
    @endif

    @if ($showForm)
        <form wire:submit="save" class="space-y-4 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
            <h2 class="text-lg font-semibold">{{ $editingId ? 'Edit plan' : 'New plan' }}</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                <flux:input wire:model="form.name" label="Name" placeholder="Starter" />
                <flux:input wire:model="form.code" label="Code" placeholder="starter" description="Lowercase, used internally." />
                <div class="sm:col-span-2">
                    <flux:input wire:model="form.description" label="Short description" placeholder="One shop getting started." />
                </div>
                <flux:input wire:model="form.price_rupees" label="Monthly price (₹, before GST)" type="number" step="0.01" min="0" />
                <flux:input wire:model="form.commission_percent" label="Commission % (optional)" type="number" step="0.01" min="0" description="Blank: the fee schedule's commission. Set: replaces it for orders placed while on this plan." />
                <flux:input wire:model="form.max_stores" label="Stores" type="number" min="0" placeholder="Unlimited" />
                <flux:input wire:model="form.max_listings_per_store" label="Products per store" type="number" min="0" placeholder="Unlimited" />
                <flux:input wire:model="form.max_staff" label="Staff (managers and pickers)" type="number" min="0" placeholder="Unlimited" />
                <flux:input wire:model="form.max_riders" label="Own riders" type="number" min="0" placeholder="Unlimited" />
                <flux:input wire:model="form.sort_order" label="Order on the plans page" type="number" min="0" />
                <div class="flex flex-col justify-end gap-2 text-sm">
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.is_public" class="rounded"> Shown to merchants (public)</label>
                    <label class="flex items-center gap-2"><input type="checkbox" wire:model="form.is_active" class="rounded"> Active (can be chosen)</label>
                    @error('form.is_active') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>
            <div class="flex gap-2">
                <flux:button variant="primary" type="submit">Save plan</flux:button>
                <flux:button type="button" wire:click="cancel">Cancel</flux:button>
            </div>
        </form>
    @endif

    <div class="overflow-x-auto rounded-xl border border-zinc-200 dark:border-zinc-700">
        <table class="min-w-full divide-y divide-zinc-200 text-sm dark:divide-zinc-700">
            <thead class="bg-zinc-50 text-left text-xs uppercase text-zinc-500 dark:bg-zinc-800/60">
                <tr>
                    <th class="px-4 py-3">Plan</th>
                    <th class="px-4 py-3">Price / month</th>
                    <th class="px-4 py-3">Stores</th>
                    <th class="px-4 py-3">Products / store</th>
                    <th class="px-4 py-3">Staff</th>
                    <th class="px-4 py-3">Riders</th>
                    <th class="px-4 py-3">Merchants</th>
                    <th class="px-4 py-3"></th>
                </tr>
            </thead>
            <tbody class="divide-y divide-zinc-200 dark:divide-zinc-700">
                @forelse ($this->plans as $plan)
                    <tr wire:key="plan-{{ $plan->id }}" class="{{ $plan->is_active ? '' : 'opacity-60' }}">
                        <td class="px-4 py-3">
                            <p class="font-semibold">{{ $plan->name }}
                                @if ($plan->id === $this->trialPlanId) <span class="ml-1 rounded bg-violet-100 px-1.5 py-0.5 text-xs text-violet-800">Trial plan</span> @endif
                                @unless ($plan->is_public) <span class="ml-1 rounded bg-zinc-100 px-1.5 py-0.5 text-xs text-zinc-700">Private</span> @endunless
                                @unless ($plan->is_active) <span class="ml-1 rounded bg-zinc-100 px-1.5 py-0.5 text-xs text-zinc-700">Inactive</span> @endunless
                            </p>
                            <p class="text-xs text-zinc-500">{{ $plan->code }}{{ $plan->commission_bps !== null ? ' · commission '.($plan->commission_bps / 100).'%' : '' }}</p>
                        </td>
                        <td class="px-4 py-3">₹{{ number_format($plan->monthly_price_paise / 100, 2) }} <span class="text-xs text-zinc-500">+ GST</span></td>
                        <td class="px-4 py-3">{{ $plan->max_stores ?? '∞' }}</td>
                        <td class="px-4 py-3">{{ $plan->max_listings_per_store ?? '∞' }}</td>
                        <td class="px-4 py-3">{{ $plan->max_staff ?? '∞' }}</td>
                        <td class="px-4 py-3">{{ $plan->max_riders ?? '∞' }}</td>
                        <td class="px-4 py-3">{{ $this->subscriberCounts[$plan->id] ?? 0 }}</td>
                        <td class="px-4 py-3 text-right"><flux:button size="sm" wire:click="edit({{ $plan->id }})">Edit</flux:button></td>
                    </tr>
                @empty
                    <tr><td colspan="8" class="px-4 py-6 text-center text-zinc-500">No plans yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <p class="text-xs text-zinc-500">Editing a plan changes it for new merchants. Merchants already on it keep the price and limits they joined with until you put them on a plan again.</p>
</div>
