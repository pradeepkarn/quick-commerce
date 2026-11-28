<?php

use App\SEO\Redirects\NotFoundLog;
use App\SEO\Redirects\ProductMatcher;
use App\SEO\Redirects\RedirectPath;
use App\SEO\Redirects\RedirectResolver;
use App\SEO\Redirects\SeoRedirect;
use App\Services\AdminActivityLogger;
use App\Support\AdminPermissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

/**
 * Admin → SEO → Redirects (docs/prompts/redirects.md): old addresses and where they go, and the addresses that
 * still end in 404.
 */
new #[Layout('layouts.admin')] #[Title('Redirects')] class extends Component {
    use WithPagination;

    #[Url(except: 'redirects')]
    public string $tab = 'redirects';

    #[Url(except: '')]
    public string $search = '';

    // The redirect form (new or editing)
    public ?int $editingId = null;
    public bool $showForm = false;
    public string $source = '';
    public string $target = '';
    public int $statusCode = 301;
    public bool $isActive = true;
    public string $note = '';
    public ?int $fromLogId = null;

    // "What happens to this address?"
    public string $testAddress = '';
    /** @var array{status: int, url: string|null, via: string}|null */
    public ?array $testResult = null;
    public bool $tested = false;

    public function updatedSearch(): void
    {
        $this->resetPage();
    }

    public function updatedTab(): void
    {
        $this->resetPage();
        $this->search = '';
    }

    #[Computed]
    public function canManage(): bool
    {
        return (bool) Auth::guard('admin')->user()?->can(AdminPermissions::SEO_MANAGE);
    }

    /**
     * @return LengthAwarePaginator<int, SeoRedirect>
     */
    #[Computed]
    public function redirects(): LengthAwarePaginator
    {
        $term = trim($this->search);

        return SeoRedirect::query()
            ->when($term !== '', fn ($q) => $q->where(fn ($w) => $w->where('source', 'like', '%'.strtolower($term).'%')->orWhere('target', 'like', '%'.$term.'%')))
            ->orderByDesc('hits')->orderByDesc('id')
            ->paginate(25);
    }

    /**
     * @return LengthAwarePaginator<int, NotFoundLog>
     */
    #[Computed]
    public function notFound(): LengthAwarePaginator
    {
        $term = trim($this->search);

        return NotFoundLog::query()->open()
            ->when($term !== '', fn ($q) => $q->where('path', 'like', '%'.strtolower($term).'%'))
            ->orderByDesc('hits')->orderByDesc('last_seen_at')
            ->paginate(25);
    }

    #[Computed]
    public function openNotFoundCount(): int
    {
        return NotFoundLog::query()->open()->count();
    }

    /**
     * A product that the address probably meant, judging by the words in it, for the "Suggested" column.
     */
    public function suggestionFor(string $path): ?string
    {
        $slug = basename((string) parse_url('/'.$path, PHP_URL_PATH));
        $product = $slug !== '' ? app(ProductMatcher::class)->match($slug) : null;

        return $product ? app(ProductMatcher::class)->urlFor($product) : null;
    }

    public function newRedirect(string $source = '', ?int $fromLogId = null, string $target = ''): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $this->resetErrorBag();
        $this->editingId = null;
        $this->fromLogId = $fromLogId;
        $this->source = $source !== '' ? '/'.$source : '';
        $this->target = $target;
        $this->statusCode = 301;
        $this->isActive = true;
        $this->note = '';
        $this->showForm = true;
    }

    public function edit(int $id): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $redirect = SeoRedirect::findOrFail($id);
        $this->resetErrorBag();
        $this->editingId = $redirect->id;
        $this->fromLogId = null;
        $this->source = '/'.$redirect->source;
        $this->target = (string) $redirect->target;
        $this->statusCode = $redirect->status_code;
        $this->isActive = $redirect->is_active;
        $this->note = (string) $redirect->note;
        $this->showForm = true;
    }

    public function save(RedirectResolver $resolver): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);

        $source = RedirectPath::normalise($this->source);
        $this->validate([
            'source' => ['required', 'string', 'max:500'],
            'statusCode' => ['required', Rule::in(array_keys(SeoRedirect::STATUS_CODES))],
            'target' => [$this->statusCode === 410 ? 'nullable' : 'required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:300'],
        ], ['target.required' => 'Say where this address should go.'], ['statusCode' => 'type']);

        if ($source === '' && $this->statusCode !== 410) {
            $this->addError('source', 'The home page cannot be redirected.');

            return;
        }
        if (SeoRedirect::where('source', $source)->where('id', '!=', $this->editingId)->exists()) {
            $this->addError('source', 'There is already a redirect for this address.');

            return;
        }
        if ($this->statusCode !== 410 && ($url = $resolver->absolute($this->target)) && RedirectPath::normalise($url) === $source) {
            $this->addError('target', 'An address cannot redirect to itself.');

            return;
        }

        $attributes = [
            'source' => $source,
            'target' => $this->statusCode === 410 ? null : trim($this->target),
            'status_code' => $this->statusCode,
            'is_active' => $this->isActive,
            'note' => trim($this->note) ?: null,
        ];

        if ($this->editingId) {
            $redirect = SeoRedirect::findOrFail($this->editingId);
            $redirect->update($attributes);
        } else {
            $redirect = SeoRedirect::create([
                ...$attributes,
                'origin' => $this->fromLogId ? 'not_found_log' : 'manual',
                'created_by_admin_id' => Auth::guard('admin')->id(),
            ]);
        }

        // The address is covered now: off the not-found list
        NotFoundLog::whereIn('path', RedirectPath::candidates('/'.$redirect->source))->open()
            ->update(['resolved_at' => now(), 'resolution' => 'redirected']);

        AdminActivityLogger::log($this->editingId ? 'seo.redirect_updated' : 'seo.redirect_created', $redirect, $attributes);

        $this->showForm = false;
        unset($this->redirects, $this->notFound, $this->openNotFoundCount);
        session()->flash('status', 'Redirect saved: /'.$redirect->source.($redirect->isGone() ? ' now tells search engines it is gone.' : ' → '.$redirect->target));
    }

    public function delete(int $id): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $redirect = SeoRedirect::findOrFail($id);
        AdminActivityLogger::log('seo.redirect_deleted', $redirect, ['source' => $redirect->source, 'target' => $redirect->target]);
        $redirect->delete();
        unset($this->redirects);
        session()->flash('status', 'Redirect deleted.');
    }

    public function ignore(int $logId): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        NotFoundLog::whereKey($logId)->update(['resolved_at' => now(), 'resolution' => 'ignored']);
        unset($this->notFound, $this->openNotFoundCount);
    }

    public function test(RedirectResolver $resolver): void
    {
        $this->validate(['testAddress' => ['required', 'string', 'max:1000']], [], ['testAddress' => 'address']);

        $address = trim($this->testAddress);
        if (preg_match('#^https?://#i', $address)) {
            $address = (string) (parse_url($address, PHP_URL_PATH) ?? '/').(($q = parse_url($address, PHP_URL_QUERY)) ? '?'.$q : '');
        }

        $this->testResult = $resolver->lookup('/'.ltrim($address, '/'));
        $this->tested = true;
    }
}; ?>

@php
    $inputClass = 'mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
@endphp

<div class="space-y-6">
    <div class="border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <a href="{{ route('admin.seo.settings') }}" wire:navigate class="text-xs font-medium text-zinc-500 hover:text-zinc-900 dark:hover:text-white">← SEO</a>
        <h1 class="mt-1 text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">Redirects</h1>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">
            Old addresses and where they go now, so links and Google results never land on "page not found".
            Addresses from the old site (<code>/shop/products/…</code>, <code>/blogs/…</code>, <code>/about</code>…)
            already go to the right place by built-in rules; a redirect here overrides them.
        </p>
    </div>

    @if (session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300" data-test="redirect-status">
            {{ session('status') }}
        </div>
    @endif

    {{-- What happens to an address --}}
    <form wire:submit="test" class="flex flex-wrap items-end gap-3 rounded-xl border border-zinc-200 bg-white p-4 dark:border-zinc-800 dark:bg-zinc-900">
        <div class="min-w-64 flex-1">
            <label for="test-address" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">What happens to this address?</label>
            <input wire:model="testAddress" id="test-address" type="text" placeholder="/shop/products/old-name or a full URL" class="{{ $inputClass }}" />
            @error('testAddress') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
        </div>
        <button type="submit" data-test="redirect-test-btn" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm font-semibold text-zinc-700 hover:bg-zinc-50 dark:border-zinc-700 dark:text-zinc-200 dark:hover:bg-zinc-800">Check</button>
        @if ($tested)
            <p class="w-full text-sm" data-test="redirect-test-result">
                @if ($testResult === null)
                    <span class="font-semibold text-red-600 dark:text-red-400">Page not found (404).</span> Nothing redirects it, unless it is a real page of the site.
                @elseif ($testResult['status'] === 410)
                    <span class="font-semibold text-zinc-800 dark:text-zinc-200">Gone (410).</span> Search engines are told to drop it.
                @else
                    <span class="font-semibold text-emerald-700 dark:text-emerald-400">{{ $testResult['status'] }} →</span>
                    <a href="{{ $testResult['url'] }}" target="_blank" rel="noopener" class="break-all underline">{{ $testResult['url'] }}</a>
                    <span class="text-zinc-500">({{ $testResult['via'] === 'rule' ? 'built-in rule for old addresses' : 'redirect' }})</span>
                @endif
            </p>
        @endif
    </form>

    <div class="flex flex-wrap items-center justify-between gap-3">
        <nav class="flex gap-2 text-sm font-medium">
            <button type="button" wire:click="$set('tab', 'redirects')" data-test="tab-redirects"
                    class="rounded-lg px-3 py-1.5 {{ $tab === 'redirects' ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">Redirects</button>
            <button type="button" wire:click="$set('tab', 'not-found')" data-test="tab-not-found"
                    class="rounded-lg px-3 py-1.5 {{ $tab === 'not-found' ? 'bg-zinc-900 text-white dark:bg-white dark:text-zinc-900' : 'text-zinc-600 hover:bg-zinc-100 dark:text-zinc-400 dark:hover:bg-zinc-800' }}">
                Not found <span class="ml-1 rounded-full bg-red-100 px-1.5 text-[11px] font-bold text-red-800 dark:bg-red-950 dark:text-red-300">{{ $this->openNotFoundCount }}</span>
            </button>
        </nav>
        <div class="flex items-center gap-2">
            <input wire:model.live.debounce.300ms="search" type="search" placeholder="Search addresses…" class="w-56 rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-sm dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
            @if ($this->canManage)
                <button type="button" wire:click="newRedirect" data-test="redirect-new-btn" class="rounded-lg bg-zinc-900 px-4 py-1.5 text-sm font-semibold text-white hover:bg-zinc-800 dark:bg-white dark:text-zinc-900">Add redirect</button>
            @endif
        </div>
    </div>

    @if ($showForm)
        <form wire:submit="save" class="space-y-4 rounded-xl border border-emerald-200 bg-emerald-50/40 p-5 dark:border-emerald-900/50 dark:bg-emerald-950/20" data-test="redirect-form">
            <div class="grid gap-4 sm:grid-cols-2">
                <div>
                    <label for="r-source" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Old address *</label>
                    <input wire:model="source" id="r-source" type="text" placeholder="/shop/products/old-name" class="{{ $inputClass }}" />
                    @error('source') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="r-target" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Goes to {{ $statusCode === 410 ? '(not needed for Gone)' : '*' }}</label>
                    <input wire:model="target" id="r-target" type="text" placeholder="/products?category=toys or a full URL" @disabled($statusCode === 410) class="{{ $inputClass }}" />
                    @error('target') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                </div>
                <div>
                    <label for="r-type" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Type</label>
                    <select wire:model.live="statusCode" id="r-type" class="{{ $inputClass }}">
                        @foreach (\App\SEO\Redirects\SeoRedirect::STATUS_CODES as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                    <p class="mt-1 text-[11px] text-zinc-500">Permanent passes the old page's Google ranking on. Gone tells Google to drop a page that will not come back.</p>
                </div>
                <div>
                    <label for="r-note" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">Note</label>
                    <input wire:model="note" id="r-note" type="text" maxlength="300" class="{{ $inputClass }}" />
                    <label class="mt-2 flex items-center gap-2 text-xs text-zinc-700 dark:text-zinc-300">
                        <input wire:model="isActive" type="checkbox" class="rounded border-zinc-300" /> On
                    </label>
                </div>
            </div>
            <div class="flex gap-2">
                <button type="submit" data-test="redirect-save-btn" class="rounded-lg bg-zinc-900 px-4 py-2 text-sm font-semibold text-white dark:bg-white dark:text-zinc-900">Save redirect</button>
                <button type="button" wire:click="$set('showForm', false)" class="rounded-lg border border-zinc-300 px-4 py-2 text-sm font-semibold dark:border-zinc-700">Cancel</button>
            </div>
        </form>
    @endif

    @if ($tab === 'redirects')
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
            <table class="min-w-full divide-y divide-zinc-100 text-sm dark:divide-zinc-800" data-test="redirects-table">
                <thead class="bg-zinc-50 text-left text-xs font-semibold text-zinc-500 dark:bg-zinc-800/50">
                    <tr><th class="px-4 py-2">Old address</th><th class="px-4 py-2">Goes to</th><th class="px-4 py-2">Type</th><th class="px-4 py-2">Hits</th><th class="px-4 py-2">Last hit</th><th class="px-4 py-2"></th></tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($this->redirects as $redirect)
                        <tr wire:key="redirect-{{ $redirect->id }}" class="{{ $redirect->is_active ? '' : 'opacity-50' }}">
                            <td class="px-4 py-2 font-mono text-xs break-all">/{{ $redirect->source }}</td>
                            <td class="px-4 py-2 text-xs break-all">{{ $redirect->isGone() ? '—' : $redirect->target }}</td>
                            <td class="px-4 py-2 text-xs">{{ $redirect->status_code }}{{ $redirect->is_active ? '' : ' (off)' }}</td>
                            <td class="px-4 py-2 text-xs">{{ $redirect->hits }}</td>
                            <td class="px-4 py-2 text-xs whitespace-nowrap">{{ $redirect->last_hit_at?->diffForHumans() ?? '—' }}</td>
                            <td class="px-4 py-2 text-right text-xs whitespace-nowrap">
                                @if ($this->canManage)
                                    <button type="button" wire:click="edit({{ $redirect->id }})" class="font-semibold text-zinc-700 hover:underline dark:text-zinc-200">Edit</button>
                                    <button type="button" wire:click="delete({{ $redirect->id }})" wire:confirm="Delete this redirect? The old address will show page not found again." class="ml-3 font-semibold text-red-600 hover:underline">Delete</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-8 text-center text-sm text-zinc-500">No redirects yet. Old-site addresses are already handled by built-in rules; add one here to send an address somewhere specific.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $this->redirects->links() }}
    @else
        <p class="text-xs text-zinc-500">Addresses that ended in "page not found" since this log started, most visited first. Turn each into a redirect, or ignore it if nothing fits. File requests and attack probes are not logged.</p>
        <div class="overflow-x-auto rounded-xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900">
            <table class="min-w-full divide-y divide-zinc-100 text-sm dark:divide-zinc-800" data-test="not-found-table">
                <thead class="bg-zinc-50 text-left text-xs font-semibold text-zinc-500 dark:bg-zinc-800/50">
                    <tr><th class="px-4 py-2">Address</th><th class="px-4 py-2">Hits</th><th class="px-4 py-2">Last seen</th><th class="px-4 py-2">Came from</th><th class="px-4 py-2">Suggested</th><th class="px-4 py-2"></th></tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($this->notFound as $log)
                        <tr wire:key="nf-{{ $log->id }}">
                            <td class="px-4 py-2 font-mono text-xs break-all">/{{ $log->path }}</td>
                            <td class="px-4 py-2 text-xs">{{ $log->hits }}</td>
                            <td class="px-4 py-2 text-xs whitespace-nowrap">{{ $log->last_seen_at?->diffForHumans() }}</td>
                            <td class="px-4 py-2 text-xs break-all text-zinc-500">{{ $log->last_referrer ?: '—' }}</td>
                            @php
                                $suggested = $this->suggestionFor($log->path);
                            @endphp
                            <td class="px-4 py-2 text-xs break-all" data-test="nf-suggested-{{ $log->id }}">
                                @if ($suggested)
                                    <a href="{{ $suggested }}" target="_blank" rel="noopener" class="underline">{{ $suggested }}</a>
                                @else
                                    <span class="text-zinc-400">—</span>
                                @endif
                            </td>
                            <td class="px-4 py-2 text-right text-xs whitespace-nowrap">
                                @if ($this->canManage)
                                    @if ($suggested)
                                        <button type="button" wire:click="newRedirect(@js($log->path), {{ $log->id }}, @js($suggested))" data-test="nf-use-suggestion-{{ $log->id }}" class="mr-3 font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Use suggestion</button>
                                    @endif
                                    <button type="button" wire:click="newRedirect(@js($log->path), {{ $log->id }})" data-test="nf-redirect-{{ $log->id }}" class="font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Redirect</button>
                                    <button type="button" wire:click="ignore({{ $log->id }})" class="ml-3 font-semibold text-zinc-500 hover:underline">Ignore</button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="px-4 py-8 text-center text-sm text-zinc-500">Nothing is ending in page not found right now.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        {{ $this->notFound->links() }}
    @endif
</div>
