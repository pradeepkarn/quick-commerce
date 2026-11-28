<?php

namespace App\Livewire\Admin;

use App\Makers\MakerConsentText;
use App\Makers\MakerService;
use App\Makers\Models\Maker;
use App\Makers\Models\MakerConsent;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;
use Livewire\WithPagination;

/**
 * Admin → Makers (docs/prompts/artisan-makers.md, A1): sign-ups from /sell-handmade and makers added by hand, each
 * with its consent record.
 */
new #[Layout('layouts.admin')] #[Title('Makers')] class extends Component {
    use WithFileUploads;
    use WithPagination;

    #[Url]
    public string $status = 'open';

    #[Url]
    public string $search = '';

    public bool $adding = false;

    /** @var array<string, string> */
    public array $form = ['name' => '', 'group_name' => '', 'mobile' => '', 'alt_mobile' => '', 'email' => '', 'craft' => '', 'district' => '', 'state' => ''];

    public string $channel = 'phone_call';

    public string $language = 'hi';

    public bool $activateNow = true;

    public bool $consentConfirmed = false;

    /** @var \Livewire\Features\SupportFileUploads\TemporaryUploadedFile|null */
    public $proof = null;

    public function mount(): void
    {
        $this->authorize(AdminPermissions::MAKERS_VIEW);
    }

    public function updatingStatus(): void
    {
        $this->resetPage();
    }

    public function updatingSearch(): void
    {
        $this->resetPage();
    }

    #[Computed]
    public function makers()
    {
        $search = trim($this->search);

        return Maker::query()
            ->when($this->status === 'open', fn ($q) => $q->where('status', '!=', Maker::WITHDRAWN))
            ->when(array_key_exists($this->status, Maker::STATUSES), fn ($q) => $q->where('status', $this->status))
            ->when($search !== '', fn ($q) => $q->where(fn ($w) => $w->where('name', 'like', "%{$search}%")
                ->orWhere('group_name', 'like', "%{$search}%")->orWhere('mobile', 'like', '%'.preg_replace('/\D/', '', $search).'%')
                ->orWhere('craft', 'like', "%{$search}%")->orWhere('state', 'like', "%{$search}%")))
            ->latest()
            ->paginate(25);
    }

    /** @return array<string, int> */
    #[Computed]
    public function counts(): array
    {
        return Maker::query()->selectRaw('status, count(*) as n')->groupBy('status')->pluck('n', 'status')->map(fn ($n) => (int) $n)->all();
    }

    public function add(MakerService $makers): void
    {
        $this->authorize(AdminPermissions::MAKERS_MANAGE);
        $this->validate([
            'consentConfirmed' => ['accepted'],
            'proof' => ['nullable', 'image', 'max:5120'],
        ], ['consentConfirmed.accepted' => 'Confirm that the maker agreed to the consent text.']);

        try {
            $maker = $makers->addByAdmin($this->form, $this->channel, $this->language, (int) auth('admin')->id(), $this->proof, $this->activateNow);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $field => $messages) {
                $this->addError('form.'.$field, $messages[0]);
            }

            return;
        } catch (\DomainException $e) {
            $this->addError('form.mobile', $e->getMessage());

            return;
        }

        AdminActivityLogger::log('makers.added', $maker, ['channel' => $this->channel, 'active' => $this->activateNow]);
        session()->flash('makers_status', "Added {$maker->name}.");
        $this->redirectRoute('admin.makers.show', $maker, navigate: true);
    }
}; ?>

@php
    $input = 'mt-1 w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
    $label = 'text-xs font-bold text-zinc-700 dark:text-zinc-300';
    $canManage = (bool) auth('admin')->user()?->can(\App\Support\AdminPermissions::MAKERS_MANAGE);
@endphp

<div class="space-y-6" data-test="makers-index">
    <div class="flex flex-col gap-3 sm:flex-row sm:items-end sm:justify-between">
        <div>
            <h1 class="text-xl font-extrabold text-zinc-900 dark:text-white">Makers</h1>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400">Handmade makers without GST who supply Khilauna. Sign-ups come from <a href="{{ route('makers.sign-up') }}" target="_blank" class="font-semibold text-sky-700 hover:underline dark:text-sky-400">/sell-handmade</a>; add makers you called or met here.</p>
        </div>
        <span class="flex gap-3">
            <a href="{{ route('admin.makers.products.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="maker-products-link">Products to review{{ ($toReview = \App\Makers\Models\MakerSubmission::whereIn('status', ['submitted', 'answered'])->count() + \App\Makers\Models\MakerPayoutChange::where('status', 'waiting')->count()) > 0 ? ' ('.$toReview.')' : '' }}</a>
            <a href="{{ route('admin.makers.purchase-orders.index') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="maker-pos-link">Purchase orders</a>
            <a href="{{ route('admin.makers.rates') }}" wire:navigate class="text-xs font-semibold text-sky-700 hover:underline dark:text-sky-400" data-test="maker-rates-link">Rates</a>
        </span>
        @if ($canManage)
            <button type="button" wire:click="$toggle('adding')" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" data-test="add-maker-btn">{{ $adding ? 'Close' : 'Add maker' }}</button>
        @endif
    </div>

    @if (session('makers_status'))
        <p class="rounded-lg bg-emerald-50 p-3 text-xs font-semibold text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300">{{ session('makers_status') }}</p>
    @endif

    @if ($adding && $canManage)
        <form wire:submit="add" class="space-y-4 rounded-2xl border-2 border-amber-300 bg-white p-6 dark:border-amber-800 dark:bg-zinc-900" data-test="add-maker-form">
            <h2 class="text-sm font-bold text-zinc-900 dark:text-white">Add a maker you called, met or messaged</h2>
            <div class="grid gap-4 sm:grid-cols-2">
                @foreach (['name' => 'Name *', 'group_name' => 'Group or SHG name', 'mobile' => 'Mobile *', 'alt_mobile' => 'Other mobile', 'email' => 'Email', 'craft' => 'What they make *', 'district' => 'District'] as $field => $fieldLabel)
                    <div>
                        <label for="am-{{ $field }}" class="{{ $label }}">{{ $fieldLabel }}</label>
                        <input id="am-{{ $field }}" type="text" wire:model="form.{{ $field }}" class="{{ $input }}" />
                        @error('form.'.$field) <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                    </div>
                @endforeach
                <div>
                    <label for="am-state" class="{{ $label }}">State *</label>
                    <select id="am-state" wire:model="form.state" class="{{ $input }}">
                        <option value="">Choose</option>
                        @foreach (\App\Support\CustomerAddressRules::STATES as $stateName)
                            <option value="{{ $stateName }}">{{ $stateName }}</option>
                        @endforeach
                    </select>
                    @error('form.state') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </div>

            <fieldset class="space-y-3 rounded-xl border border-zinc-200 p-4 dark:border-zinc-800">
                <legend class="px-1 text-xs font-bold text-zinc-800 dark:text-zinc-200">Their consent</legend>
                <div class="grid gap-4 sm:grid-cols-2">
                    <div>
                        <label for="am-channel" class="{{ $label }}">How they agreed</label>
                        <select id="am-channel" wire:model="channel" class="{{ $input }}">
                            @foreach (\App\Makers\Models\MakerConsent::CHANNELS as $value => $channelLabel)
                                @continue($value === 'web_form')
                                <option value="{{ $value }}">{{ $channelLabel }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div>
                        <label for="am-language" class="{{ $label }}">Language the text was given in</label>
                        <select id="am-language" wire:model.live="language" class="{{ $input }}">
                            @foreach (\App\Makers\MakerConsentText::LANGUAGES as $code => $languageName)
                                <option value="{{ $code }}">{{ $languageName }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
                <p class="rounded-lg bg-zinc-50 p-3 text-xs text-zinc-700 dark:bg-zinc-800 dark:text-zinc-300" lang="{{ $language }}" data-test="consent-text">{{ \App\Makers\MakerConsentText::text($language) }}</p>
                <label class="flex items-start gap-2 text-xs text-zinc-700 dark:text-zinc-300">
                    <input type="checkbox" wire:model="consentConfirmed" class="mt-0.5 rounded" />
                    <span>The maker heard or read this text and agreed to it. Your name and the time are saved with it.</span>
                </label>
                @error('consentConfirmed') <p class="text-xs text-red-600">{{ $message }}</p> @enderror
                <div>
                    <label for="am-proof" class="{{ $label }}">Photo of a signed form (optional)</label>
                    <input id="am-proof" type="file" wire:model="proof" accept="image/*" class="mt-1 block text-xs" />
                    @error('proof') <p class="mt-1 text-xs text-red-600">{{ $message }}</p> @enderror
                </div>
            </fieldset>

            <label class="flex items-center gap-2 text-xs text-zinc-700 dark:text-zinc-300">
                <input type="checkbox" wire:model="activateNow" class="rounded" /> Mark them active now (you've spoken to them)
            </label>
            <button type="submit" class="rounded-lg bg-zinc-900 px-4 py-2 text-xs font-bold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900" data-test="add-maker-save">Add maker</button>
        </form>
    @endif

    <div class="flex flex-wrap items-center gap-2 text-xs">
        @foreach (['open' => 'Leads and active', \App\Makers\Models\Maker::LEAD => 'Leads', \App\Makers\Models\Maker::ACTIVE => 'Active', \App\Makers\Models\Maker::WITHDRAWN => 'Withdrawn', 'all' => 'All'] as $value => $filterLabel)
            <button type="button" wire:click="$set('status', '{{ $value }}')" class="rounded-lg px-3 py-1.5 font-semibold {{ $status === $value ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'border border-zinc-300 text-zinc-700 dark:border-zinc-700 dark:text-zinc-300' }}">
                {{ $filterLabel }}@if (isset($this->counts[$value])) ({{ $this->counts[$value] }})@endif
            </button>
        @endforeach
        <input type="search" wire:model.live.debounce.400ms="search" placeholder="Name, mobile, craft, state" class="ml-auto w-56 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-xs dark:border-zinc-700 dark:bg-zinc-900 dark:text-white" />
    </div>

    <div class="overflow-x-auto rounded-2xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
        <table class="min-w-full text-xs">
            <thead class="bg-zinc-50 text-left text-zinc-500 dark:bg-zinc-800/50 dark:text-zinc-400">
                <tr><th class="px-4 py-2">Maker</th><th class="px-4 py-2">Makes</th><th class="px-4 py-2">Where</th><th class="px-4 py-2">Mobile</th><th class="px-4 py-2">Status</th><th class="px-4 py-2">Added</th></tr>
            </thead>
            <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                @forelse ($this->makers as $maker)
                    <tr data-test="maker-row">
                        <td class="px-4 py-2"><a href="{{ route('admin.makers.show', $maker) }}" wire:navigate class="font-semibold text-zinc-900 hover:underline dark:text-white">{{ $maker->name }}</a>@if ($maker->group_name)<p class="text-zinc-500">{{ $maker->group_name }}</p>@endif</td>
                        <td class="px-4 py-2 text-zinc-700 dark:text-zinc-300">{{ $maker->craft }}</td>
                        <td class="px-4 py-2 text-zinc-700 dark:text-zinc-300">{{ $maker->district ? $maker->district.', ' : '' }}{{ $maker->state }}</td>
                        <td class="px-4 py-2 font-mono text-zinc-700 dark:text-zinc-300">{{ $maker->mobile }}</td>
                        <td class="px-4 py-2"><span class="rounded-md px-2 py-0.5 font-semibold {{ match ($maker->status) { 'active' => 'bg-emerald-50 text-emerald-800 dark:bg-emerald-950/40 dark:text-emerald-300', 'withdrawn' => 'bg-zinc-100 text-zinc-500 dark:bg-zinc-800', default => 'bg-amber-50 text-amber-800 dark:bg-amber-950/40 dark:text-amber-300' } }}">{{ \App\Makers\Models\Maker::STATUSES[$maker->status] ?? $maker->status }}</span></td>
                        <td class="px-4 py-2 text-zinc-500">@date($maker->created_at) · {{ $maker->source === 'web_form' ? 'sign-up page' : 'by admin' }}</td>
                    </tr>
                @empty
                    <tr><td colspan="6" class="px-4 py-6 text-center text-zinc-500">No makers here yet.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>

    {{ $this->makers->links() }}
</div>
