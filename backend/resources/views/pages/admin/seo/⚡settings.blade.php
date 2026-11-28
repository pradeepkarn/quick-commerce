<?php

use App\SEO\Enums\SeoSubjectType;
use App\SEO\Models\SeoOverride;
use App\SEO\SeoData;
use App\SEO\Services\SeoDefaults;
use App\SEO\Services\SeoOverrideService;
use App\SEO\Services\SeoSettingsService;
use App\SEO\Support\PicksShareImage;
use App\SEO\Support\TitlePattern;
use App\Support\AdminPermissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithPagination;

new #[Layout('layouts.admin')] #[Title('SEO')] class extends Component {
    use PicksShareImage;
    use WithPagination;

    public string $googleVerification = '';

    public string $bingVerification = '';

    /** @var array<string, string> Title pattern per page kind */
    public array $titlePatterns = [];

    /** @var array<string, string> Description pattern per page kind */
    public array $descriptionPatterns = [];

    public string $siteDescription = '';

    #[Url(as: 'type')]
    public string $overrideType = '';

    public function mount(SeoSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::SEO_VIEW);
        $this->loadSettings($settings);
    }

    public function saveVerification(SeoSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $this->resetErrorBag();

        $this->validate([
            'googleVerification' => ['nullable', 'string', 'max:500'],
            'bingVerification' => ['nullable', 'string', 'max:500'],
        ]);

        foreach (['googleVerification', 'bingVerification'] as $field) {
            try {
                $settings->parseVerificationCode($this->{$field});
            } catch (InvalidArgumentException $e) {
                $this->addError($field, $e->getMessage());
            }
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $settings->saveVerification($this->googleVerification, $this->bingVerification, auth('admin')->id());
        // Show what is stored: the code alone, even when a whole meta tag was pasted
        $this->loadSettings($settings);

        session()->flash('status', 'Verification codes saved. They are on the home page now.');
    }

    public function savePatterns(SeoSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $this->resetErrorBag();

        foreach (TitlePattern::PLACEHOLDERS as $kind => $placeholders) {
            foreach (['titlePatterns', 'descriptionPatterns'] as $field) {
                try {
                    $settings->cleanPatterns([$kind => $this->{$field}[$kind] ?? null]);
                } catch (InvalidArgumentException $e) {
                    $this->addError("{$field}.{$kind}", $e->getMessage());
                }
            }
        }

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        $settings->savePatterns($this->titlePatterns, $this->descriptionPatterns, auth('admin')->id());
        $this->loadSettings($settings);

        session()->flash('status', 'Patterns saved. Pages without their own SEO use them now.');
    }

    public function saveDefaults(SeoSettingsService $settings): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        $this->validate(['siteDescription' => ['nullable', 'string', 'max:'.SeoSettingsService::DESCRIPTION_MAX]]);

        try {
            $settings->saveDefaults($this->siteDescription, $this->imageMediaId, auth('admin')->id());
        } catch (InvalidArgumentException $e) {
            $this->addError('siteDescription', $e->getMessage());

            return;
        }

        $this->loadSettings($settings);
        session()->flash('status', 'Site description and default share image saved.');
    }

    public function updatedOverrideType(): void
    {
        $this->resetPage();
    }

    /**
     * Re-render after the SEO editor saves, so the lists follow.
     */
    #[On('seo-saved')]
    public function refreshAfterSeoSave(): void {}

    /**
     * The pattern filled in for a real record, as typed (before saving).
     *
     * @param  'title'|'description'  $field
     */
    public function patternExample(string $kind, string $field): ?string
    {
        $pattern = SeoData::plainText(($field === 'title' ? $this->titlePatterns : $this->descriptionPatterns)[$kind] ?? null);
        $sample = $this->samples[$kind] ?? null;

        if ($pattern === null || $sample === null || TitlePattern::unknownPlaceholders($kind, $pattern) !== []) {
            return null;
        }

        $text = TitlePattern::fill($pattern, $sample['values']);

        return $field === 'title' ? SeoData::make(title: $text)->formattedTitle() : SeoData::sanitizeDescription($text);
    }

    /**
     * @return array<string, array{name: string, values: array<string, string|null>}|null>
     */
    #[Computed]
    public function samples(): array
    {
        $defaults = app(SeoDefaults::class);

        return collect(TitlePattern::PLACEHOLDERS)->keys()->mapWithKeys(fn (string $kind) => [$kind => $defaults->sample($kind)])->all();
    }

    /**
     * The fixed pages with their admin-set SEO, if any.
     *
     * @return list<array{route: string, name: string, path: string, custom: bool, hidden: bool}>
     */
    #[Computed]
    public function fixedPages(): array
    {
        $overrides = app(SeoOverrideService::class);

        return collect(SeoSubjectType::ROUTES)->map(function (string $name, string $route) use ($overrides) {
            $override = $overrides->find(SeoSubjectType::Route, $route);

            return [
                'route' => $route,
                'name' => $name,
                'path' => route($route, [], false),
                'custom' => $override !== null,
                'hidden' => (bool) $override?->noindex,
            ];
        })->values()->all();
    }

    /**
     * Every page with custom SEO, most recently changed first.
     *
     * @return LengthAwarePaginator<int, SeoOverride>
     */
    #[Computed]
    public function overrides(): LengthAwarePaginator
    {
        $type = SeoSubjectType::tryFrom($this->overrideType);

        return SeoOverride::query()
            ->when($type, fn ($q) => $q->where('subject_type', $type))
            ->latest('updated_at')
            ->paginate(20);
    }

    protected function shareImageAltText(): string
    {
        return brand_name();
    }

    protected function loadSettings(SeoSettingsService $settings): void
    {
        $values = $settings->get();
        $this->googleVerification = (string) $values['google_verification'];
        $this->bingVerification = (string) $values['bing_verification'];
        $this->siteDescription = (string) $values['default_description'];
        $this->imageMediaId = $values['default_og_media_id'];

        foreach (array_keys(TitlePattern::PLACEHOLDERS) as $kind) {
            $this->titlePatterns[$kind] = $values['title_patterns'][$kind] ?? '';
            $this->descriptionPatterns[$kind] = $values['description_patterns'][$kind] ?? '';
        }
    }
}; ?>

@php
    $canManage = auth('admin')->user()?->can('seo.manage');
    $inputClass = 'mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 disabled:opacity-60 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white';
@endphp

<div class="space-y-6">
    <div class="border-b border-zinc-200 pb-5 dark:border-zinc-800">
        <h1 class="text-2xl font-bold tracking-tight text-zinc-900 dark:text-white">SEO</h1>
        <p class="text-sm text-zinc-500 dark:text-zinc-400">
            How the shop appears in search results and when shared. Products, categories, verticals and seller stores
            also have an SEO button on their own admin screens; CMS pages have one in the page builder.
        </p>
        <a href="{{ route('admin.seo.redirects') }}" wire:navigate data-test="seo-redirects-link"
           class="mt-3 inline-flex items-center gap-1 text-sm font-semibold text-emerald-700 hover:underline dark:text-emerald-400">Redirects and pages not found →</a>
    </div>

    @if (session('status'))
        <div class="rounded-xl border border-emerald-200 bg-emerald-50 p-4 text-sm text-emerald-800 dark:border-emerald-900/50 dark:bg-emerald-950/30 dark:text-emerald-300">
            {{ session('status') }}
        </div>
    @endif

    {{-- Patterns --}}
    <section class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Title and description patterns</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            Write the search-result text once for every page of a kind. A page's own SEO still wins; an empty pattern keeps the built-in text.
            The site name is added after titles automatically.
        </p>

        <form wire:submit="savePatterns" class="mt-5 space-y-6">
            @foreach (TitlePattern::PLACEHOLDERS as $kind => $placeholders)
                @php($sample = $this->samples[$kind] ?? null)
                <fieldset wire:key="pattern-{{ $kind }}" class="space-y-3 rounded-lg border border-zinc-200 p-4 dark:border-zinc-800">
                    <legend class="px-1 text-sm font-semibold text-zinc-800 dark:text-zinc-200">{{ SeoSubjectType::from($kind)->label() }} pages</legend>
                    <p class="text-[11px] text-zinc-500 dark:text-zinc-400">
                        Placeholders:
                        @foreach ($placeholders as $placeholder)
                            <code class="rounded bg-zinc-100 px-1 dark:bg-zinc-800">{{ '{'.$placeholder.'}' }}</code>
                        @endforeach
                    </p>

                    @foreach (['title' => 'titlePatterns', 'description' => 'descriptionPatterns'] as $field => $property)
                        <div>
                            <label for="pattern-{{ $kind }}-{{ $field }}" class="block text-xs font-medium text-zinc-700 dark:text-zinc-300">
                                {{ $field === 'title' ? 'Title' : 'Description' }}
                            </label>
                            <input wire:model.live.debounce.500ms="{{ $property }}.{{ $kind }}" id="pattern-{{ $kind }}-{{ $field }}" type="text"
                                   maxlength="{{ TitlePattern::MAX_LENGTH }}" @disabled(! $canManage)
                                   placeholder="{{ $field === 'title' ? ($kind === 'product' ? '{title} by {brand}' : '{'.$placeholders[0].'}') : 'Built-in text' }}"
                                   class="{{ $inputClass }}" />
                            @error("{$property}.{$kind}") <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                            @if ($sample && ($example = $this->patternExample($kind, $field)))
                                <p class="mt-1 text-[11px] text-zinc-500 dark:text-zinc-400" data-test="pattern-example">
                                    For “{{ \Illuminate\Support\Str::limit($sample['name'], 40) }}”: <span class="text-zinc-800 dark:text-zinc-200">{{ $example }}</span>
                                </p>
                            @endif
                        </div>
                    @endforeach
                </fieldset>
            @endforeach

            @if ($canManage)
                <div class="flex justify-end">
                    <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="savePatterns">Save patterns</button>
                </div>
            @endif
        </form>
    </section>

    {{-- Site description and default share image --}}
    <section class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Site description and default share image</h2>

        <form wire:submit="saveDefaults" class="mt-5 space-y-5">
            <div>
                <div class="flex items-baseline justify-between">
                    <label for="seo-site-description" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Site description</label>
                    <x-admin.seo-counter :length="mb_strlen($siteDescription)" :limit="155" />
                </div>
                <textarea wire:model.live.debounce.500ms="siteDescription" id="seo-site-description" rows="2" maxlength="{{ SeoSettingsService::DESCRIPTION_MAX }}" @disabled(! $canManage)
                          placeholder="{{ app(SeoDefaults::class)->homeDescription() }}" class="{{ $inputClass }}"></textarea>
                <p class="mt-1 text-[11px] text-zinc-400">
                    The home page's description when its CMS page has none. Other pages never borrow it: Google treats one description on many pages as duplicate.
                </p>
                @error('siteDescription') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>

            @if ($canManage)
                <x-admin.seo-image-field :chosen="$this->chosenImage" :library="$this->imageLibrary" label="Default share image"
                                         help="Used when a shared page has no image of its own (otherwise the logo). Best at 1200 × 630." />
                <div class="flex justify-end">
                    <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="saveDefaults">Save</button>
                </div>
            @elseif ($this->chosenImage)
                <div>
                    <p class="text-sm font-medium text-zinc-700 dark:text-zinc-300">Default share image</p>
                    <img src="{{ $this->chosenImage->url() }}" alt="{{ $this->chosenImage->alt_text }}" class="mt-2 h-16 w-28 rounded-md object-cover" />
                </div>
            @endif
        </form>
    </section>

    {{-- Verification --}}
    <section class="rounded-xl border border-zinc-200 bg-white p-6 shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Search engine verification</h2>
        <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">
            Google Search Console and Bing Webmaster Tools ask you to prove you own the site with an HTML tag.
            Paste the whole tag or just its code; it is added to the home page.
        </p>

        <form wire:submit="saveVerification" class="mt-5 space-y-4">
            <div>
                <label for="seo-google" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Google Search Console</label>
                <input wire:model="googleVerification" id="seo-google" type="text" @disabled(! $canManage)
                       placeholder='<meta name="google-site-verification" content="…" />' class="{{ $inputClass }} font-mono" />
                @error('googleVerification') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>

            <div>
                <label for="seo-bing" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Bing Webmaster Tools</label>
                <input wire:model="bingVerification" id="seo-bing" type="text" @disabled(! $canManage)
                       placeholder='<meta name="msvalidate.01" content="…" />' class="{{ $inputClass }} font-mono" />
                @error('bingVerification') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
            </div>

            @if ($canManage)
                <div class="flex justify-end">
                    <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="saveVerification">Save codes</button>
                </div>
            @endif
        </form>
    </section>

    {{-- Fixed pages --}}
    <section class="rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <div class="p-6 pb-3">
            <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Fixed pages</h2>
            <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Pages built into the shop.</p>
        </div>
        <ul class="divide-y divide-zinc-100 dark:divide-zinc-800">
            @foreach ($this->fixedPages as $page)
                <li wire:key="fixed-{{ $page['route'] }}" class="flex items-center justify-between gap-4 px-6 py-3">
                    <div>
                        <p class="text-sm font-medium text-zinc-900 dark:text-white">{{ $page['name'] }}</p>
                        <p class="font-mono text-xs text-zinc-400">{{ $page['path'] }}</p>
                    </div>
                    <div class="flex items-center gap-3">
                        @if ($page['hidden'])
                            <span class="rounded bg-zinc-100 px-1.5 py-0.5 text-[10px] font-bold text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">HIDDEN FROM SEARCH</span>
                        @elseif ($page['custom'])
                            <span class="rounded bg-sky-100 px-1.5 py-0.5 text-[10px] font-bold text-sky-800 dark:bg-sky-950 dark:text-sky-300">CUSTOM</span>
                        @else
                            <span class="text-xs text-zinc-400">Automatic</span>
                        @endif
                        @if ($canManage)
                            <button type="button" class="btn-secondary text-xs"
                                    wire:click="$dispatch('open-seo-editor', { type: 'route', key: '{{ $page['route'] }}' })">
                                SEO
                            </button>
                        @endif
                    </div>
                </li>
            @endforeach
        </ul>
    </section>

    {{-- Every page with custom SEO --}}
    <section class="rounded-xl border border-zinc-200 bg-white shadow-xs dark:border-zinc-800 dark:bg-zinc-900">
        <div class="flex flex-col gap-3 p-6 pb-3 sm:flex-row sm:items-end sm:justify-between">
            <div>
                <h2 class="text-base font-semibold text-zinc-900 dark:text-white">Pages with custom SEO</h2>
                <p class="mt-1 text-sm text-zinc-500 dark:text-zinc-400">Every page whose SEO was set by hand, most recently changed first.</p>
            </div>
            <select wire:model.live="overrideType" aria-label="Filter by kind"
                    class="rounded-lg border border-zinc-300 bg-white px-3 py-1.5 text-sm text-zinc-900 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white">
                <option value="">All kinds</option>
                @foreach (SeoSubjectType::cases() as $case)
                    <option value="{{ $case->value }}">{{ $case->label() }}</option>
                @endforeach
            </select>
        </div>

        @php($overrideService = app(SeoOverrideService::class))
        <div class="overflow-x-auto">
            <table class="min-w-full divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                <thead class="bg-zinc-50 text-left text-xs font-semibold uppercase tracking-wide text-zinc-500 dark:bg-zinc-800/50 dark:text-zinc-400">
                    <tr>
                        <th class="px-6 py-2">Page</th>
                        <th class="px-6 py-2">Set</th>
                        <th class="px-6 py-2">Changed</th>
                        <th class="px-6 py-2"></th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-zinc-100 dark:divide-zinc-800">
                    @forelse ($this->overrides as $override)
                        @php($described = $overrideService->describe($override->subject_type, $override->subject_key))
                        <tr wire:key="override-{{ $override->id }}" data-test="override-row">
                            <td class="px-6 py-3">
                                <p class="font-medium text-zinc-900 dark:text-white">{{ $described['name'] ?? 'Deleted '.strtolower($override->subject_type->label()) }}</p>
                                <p class="text-xs text-zinc-400">{{ $override->subject_type->label() }}</p>
                            </td>
                            <td class="px-6 py-3 text-xs text-zinc-600 dark:text-zinc-300">
                                {{ collect(['Title' => $override->title, 'Description' => $override->description, 'Image' => $override->og_media_id])->filter()->keys()->implode(', ') ?: '—' }}
                                @if ($override->noindex)
                                    <span class="ml-1 rounded bg-zinc-100 px-1.5 py-0.5 text-[10px] font-bold text-zinc-600 dark:bg-zinc-800 dark:text-zinc-300">HIDDEN</span>
                                @endif
                            </td>
                            <td class="px-6 py-3 text-xs text-zinc-500 dark:text-zinc-400">{{ format_datetime($override->updated_at) }}</td>
                            <td class="px-6 py-3 text-right">
                                @if ($canManage && $described)
                                    <button type="button" class="btn-secondary text-xs"
                                            wire:click="$dispatch('open-seo-editor', { type: '{{ $override->subject_type->value }}', key: '{{ $override->subject_key }}' })">
                                        Edit
                                    </button>
                                @endif
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="4" class="px-6 py-8 text-center text-sm text-zinc-400">No page has custom SEO yet.</td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
        @if ($this->overrides->hasPages())
            <div class="border-t border-zinc-100 px-6 py-3 dark:border-zinc-800">{{ $this->overrides->links() }}</div>
        @endif
    </section>

    @if ($canManage)
        <livewire:admin.seo-editor />
    @endif
</div>
