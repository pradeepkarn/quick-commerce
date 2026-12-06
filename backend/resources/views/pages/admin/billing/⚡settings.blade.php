<?php

use App\Billing\Models\BillingSetting;
use App\Billing\Models\Plan;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Component;

new #[Layout('layouts.admin')] #[Title('Billing Settings')] class extends Component {
    public bool $auto_trial = true;

    public ?string $trial_plan_id = null;

    public string $trial_days = '30';

    public string $grace_days = '7';

    public function mount(): void
    {
        $this->authorizeManage();
        $settings = BillingSetting::current();
        $this->auto_trial = $settings->auto_trial;
        $this->trial_plan_id = $settings->trial_plan_id === null ? null : (string) $settings->trial_plan_id;
        $this->trial_days = (string) $settings->trial_days;
        $this->grace_days = (string) $settings->grace_days;
    }

    /** @return Collection<int, Plan> */
    #[Computed]
    public function plans(): Collection
    {
        return Plan::query()->where('is_active', true)->orderBy('sort_order')->get();
    }

    public function save(): void
    {
        $this->authorizeManage();
        $data = $this->validate([
            'auto_trial' => ['boolean'],
            'trial_plan_id' => ['nullable', Rule::requiredIf($this->auto_trial), Rule::exists('plans', 'id')->where('is_active', true)],
            'trial_days' => ['required', 'integer', 'min:1', 'max:365'],
            'grace_days' => ['required', 'integer', 'min:0', 'max:60'],
        ], ['trial_plan_id.required' => 'Choose the plan whose limits apply during the free trial.']);

        $settings = BillingSetting::current();
        $settings->update([
            'auto_trial' => (bool) $data['auto_trial'],
            'trial_plan_id' => $data['trial_plan_id'] === null || $data['trial_plan_id'] === '' ? null : (int) $data['trial_plan_id'],
            'trial_days' => (int) $data['trial_days'],
            'grace_days' => (int) $data['grace_days'],
        ]);
        AdminActivityLogger::log('billing.settings.updated', $settings, $settings->getChanges());
        session()->flash('billing_settings_status', 'Billing settings saved. New trials use them; running trials keep their end date.');
    }

    private function authorizeManage(): void
    {
        abort_unless(auth('admin')->user()?->can(AdminPermissions::BILLING_PLANS_MANAGE), 403);
    }
}; ?>

<div class="max-w-3xl space-y-6">
    @include('partials.admin-billing-nav')

    <div>
        <h1 class="text-2xl font-bold">Billing settings</h1>
        <p class="text-sm text-zinc-500">How the free trial and late payments work for merchants.</p>
    </div>

    @if (session('billing_settings_status'))
        <p role="status" class="rounded-lg bg-green-50 px-4 py-2 text-sm text-green-800 dark:bg-green-950/40 dark:text-green-200">{{ session('billing_settings_status') }}</p>
    @endif

    <form wire:submit="save" class="space-y-5 rounded-xl border border-zinc-200 bg-white p-5 dark:border-zinc-700 dark:bg-zinc-900">
        <label class="flex items-start gap-3 text-sm">
            <input type="checkbox" wire:model.live="auto_trial" class="mt-1 rounded">
            <span>
                <span class="font-medium">Start a free trial when a merchant is approved</span>
                <span class="block text-zinc-500">Off: approved merchants have no plan until you put them on one.</span>
            </span>
        </label>

        <div>
            <flux:select wire:model="trial_plan_id" label="Trial plan" description="Its limits apply during the free trial.">
                <flux:select.option value="">No trial plan</flux:select.option>
                @foreach ($this->plans as $plan)
                    <flux:select.option value="{{ $plan->id }}">{{ $plan->name }} (₹{{ number_format($plan->monthly_price_paise / 100) }}/month after the trial)</flux:select.option>
                @endforeach
            </flux:select>
            @error('trial_plan_id') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
        </div>

        <div class="grid gap-4 sm:grid-cols-2">
            <div>
                <flux:input wire:model="trial_days" label="Free trial length (days)" type="number" min="1" max="365" />
                @error('trial_days') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
            <div>
                <flux:input wire:model="grace_days" label="Grace period (days)" type="number" min="0" max="60" description="Full access after a failed payment or the trial's end, before selling pauses (billing Phase 3)." />
                @error('grace_days') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
            </div>
        </div>

        <flux:button variant="primary" type="submit">Save settings</flux:button>
    </form>
</div>
