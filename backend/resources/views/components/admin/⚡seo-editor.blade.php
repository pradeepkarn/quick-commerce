<?php

use App\SEO\Enums\SeoSubjectType;
use App\SEO\SeoData;
use App\SEO\Services\SeoOverrideService;
use App\SEO\Support\PicksShareImage;
use App\Support\AdminPermissions;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * The SEO editor for one storefront page, shared by every admin screen that has an "SEO" button. Screens open it
 * with $dispatch('open-seo-editor', { type: 'category', key: 5 }); include <livewire:admin.seo-editor /> once.
 */
new class extends Component {
    use PicksShareImage;

    public bool $open = false;

    public string $subjectType = '';

    public string $subjectKey = '';

    public string $title = '';

    public string $description = '';

    public bool $noindex = false;

    public bool $hasOverride = false;

    public ?string $status = null;

    #[On('open-seo-editor')]
    public function openEditor(string $type, string|int $key): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);

        $this->subjectType = $type;
        $this->subjectKey = (string) $key;
        abort_unless($this->subject !== null, 404);

        $override = app(SeoOverrideService::class)->find(SeoSubjectType::from($type), $this->subjectKey);
        $this->title = (string) $override?->title;
        $this->description = (string) $override?->description;
        $this->noindex = (bool) $override?->noindex;
        $this->imageMediaId = $override?->og_media_id;
        $this->hasOverride = $override !== null;

        $this->resetValidation();
        $this->status = null;
        $this->open = true;
    }

    public function save(): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        abort_unless($this->subject !== null, 404);

        $this->validate([
            'title' => ['nullable', 'string', 'max:'.SeoOverrideService::TITLE_MAX],
            'description' => ['nullable', 'string', 'max:'.SeoOverrideService::DESCRIPTION_MAX],
            'noindex' => ['boolean'],
        ]);

        try {
            $override = app(SeoOverrideService::class)->save(
                SeoSubjectType::from($this->subjectType),
                $this->subjectKey,
                $this->title,
                $this->description,
                $this->noindex,
                auth('admin')->id(),
                $this->imageMediaId,
            );
        } catch (InvalidArgumentException $e) {
            $this->addError('imageUpload', $e->getMessage());

            return;
        }

        $this->open = false;
        $this->status = $override
            ? "SEO saved for {$this->subject['name']}."
            : "{$this->subject['name']} is back to automatic SEO.";
        $this->dispatch('seo-saved', type: $this->subjectType, key: $this->subjectKey);
    }

    public function resetToAutomatic(): void
    {
        $this->authorize(AdminPermissions::SEO_MANAGE);
        abort_unless($this->subject !== null, 404);

        app(SeoOverrideService::class)->clear(SeoSubjectType::from($this->subjectType), $this->subjectKey);

        $this->open = false;
        $this->status = "{$this->subject['name']} is back to automatic SEO.";
        $this->dispatch('seo-saved', type: $this->subjectType, key: $this->subjectKey);
    }

    public function close(): void
    {
        $this->open = false;
    }

    protected function shareImageAltText(): string
    {
        return $this->subject['name'] ?? 'Share image';
    }

    /**
     * The page being edited; null for an unknown type or a record that does not exist.
     *
     * @return array{name: string, path: ?string, default_title: string, default_description: ?string}|null
     */
    #[Computed]
    public function subject(): ?array
    {
        $type = SeoSubjectType::tryFrom($this->subjectType);

        return $type ? app(SeoOverrideService::class)->describe($type, $this->subjectKey) : null;
    }

    /**
     * How the page would look in Google with the current field values.
     *
     * @return array{title: string, description: ?string, url: string}
     */
    #[Computed]
    public function preview(): array
    {
        $subject = $this->subject;
        $seo = SeoData::make(
            title: SeoData::plainText($this->title) ?? $subject['default_title'] ?? '',
            description: SeoData::plainText($this->description) ?? $subject['default_description'] ?? null,
        );

        return [
            'title' => $seo->formattedTitle(),
            'description' => $seo->description,
            'url' => url($subject['path'] ?? '/'),
        ];
    }
}; ?>

<div>
    @if ($status)
        <div wire:key="seo-status-{{ md5($status) }}"
             x-data="{ show: true }" x-init="setTimeout(() => show = false, 4000)" x-show="show" x-transition
             class="fixed bottom-4 right-4 z-50 rounded-lg border border-emerald-200 bg-emerald-50 px-4 py-3 text-sm font-medium text-emerald-800 shadow-lg dark:border-emerald-900/50 dark:bg-emerald-950 dark:text-emerald-200"
             role="status">
            {{ $status }}
        </div>
    @endif

    @if ($open && $this->subject)
        @php
            $subject = $this->subject;
            $preview = $this->preview;
            $titleLength = mb_strlen(filled($title) ? $title : $subject['default_title']);
            $descriptionLength = mb_strlen((string) (filled($description) ? $description : $subject['default_description']));
        @endphp

        <div class="fixed inset-0 z-50 flex items-center justify-center p-4" role="dialog" aria-modal="true" aria-labelledby="seo-editor-heading">
            <div wire:click="close" class="fixed inset-0 bg-zinc-950/60 backdrop-blur-xs"></div>

            <div class="relative max-h-[90vh] w-full max-w-2xl overflow-y-auto rounded-xl border border-zinc-200 bg-white p-6 shadow-xl dark:border-zinc-800 dark:bg-zinc-900">
                <div class="flex items-start justify-between gap-4 border-b border-zinc-100 pb-4 dark:border-zinc-800">
                    <div>
                        <h3 id="seo-editor-heading" class="text-lg font-bold text-zinc-900 dark:text-white">SEO</h3>
                        <p class="text-xs text-zinc-500 dark:text-zinc-400">
                            {{ SeoSubjectType::from($subjectType)->label() }}: {{ $subject['name'] }}
                        </p>
                    </div>
                    <button wire:click="close" type="button" class="text-zinc-400 hover:text-zinc-600 dark:hover:text-zinc-200" aria-label="Close">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2">
                            <path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12"/>
                        </svg>
                    </button>
                </div>

                <form wire:submit="save" class="mt-4 space-y-5">
                    <p class="text-xs text-zinc-500 dark:text-zinc-400">
                        Leave a field empty to keep the automatic text, shown in grey.
                    </p>

                    <div>
                        <div class="flex items-baseline justify-between">
                            <label for="seo-title" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Title in search results</label>
                            <x-admin.seo-counter :length="$titleLength" :limit="SeoData::TITLE_LIMIT" data-test="seo-title-count" />
                        </div>
                        <input wire:model.live.debounce.400ms="title" type="text" id="seo-title" maxlength="{{ SeoOverrideService::TITLE_MAX }}"
                               placeholder="{{ $subject['default_title'] }}"
                               class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white" />
                        <p class="mt-1 text-[11px] text-zinc-400">The site name is added after it automatically.</p>
                        @error('title') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <div>
                        <div class="flex items-baseline justify-between">
                            <label for="seo-description" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Meta description</label>
                            <x-admin.seo-counter :length="$descriptionLength" :limit="155" data-test="seo-description-count" />
                        </div>
                        <textarea wire:model.live.debounce.400ms="description" id="seo-description" rows="3" maxlength="{{ SeoOverrideService::DESCRIPTION_MAX }}"
                                  placeholder="{{ $subject['default_description'] }}"
                                  class="mt-1 block w-full rounded-lg border border-zinc-300 bg-white px-3 py-2 text-sm text-zinc-900 focus:border-zinc-500 focus:outline-hidden focus:ring-1 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800 dark:text-white"></textarea>
                        <p class="mt-1 text-[11px] text-zinc-400">Google shows about 155 characters; longer text is cut at a word.</p>
                        @error('description') <p class="mt-1 text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror
                    </div>

                    <label class="flex cursor-pointer items-start gap-2.5 rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
                        <input wire:model.live="noindex" type="checkbox"
                               class="mt-0.5 rounded border-zinc-300 text-zinc-900 focus:ring-zinc-500 dark:border-zinc-700 dark:bg-zinc-800" />
                        <span>
                            <span class="block text-sm font-medium text-zinc-800 dark:text-zinc-200">Hide from search engines</span>
                            <span class="block text-[11px] text-zinc-500 dark:text-zinc-400">
                                The page stays open to visitors but asks Google not to list it, and leaves the sitemap.
                            </span>
                        </span>
                    </label>

                    <x-admin.seo-image-field :chosen="$this->chosenImage" :library="$this->imageLibrary" />

                    <x-admin.seo-preview :title="$preview['title']" :description="$preview['description']" :url="$preview['url']" :hidden="$noindex" />

                    <div class="flex flex-wrap items-center justify-between gap-3 border-t border-zinc-100 pt-4 dark:border-zinc-800">
                        <div>
                            @if ($hasOverride)
                                <button type="button" wire:click="resetToAutomatic"
                                        wire:confirm="Remove the custom SEO for {{ $subject['name'] }} and go back to the automatic text?"
                                        class="text-xs font-semibold text-red-600 hover:text-red-700 dark:text-red-400">
                                    Reset to automatic
                                </button>
                            @endif
                        </div>
                        <div class="flex items-center gap-3">
                            <button type="button" wire:click="close" class="btn-secondary">Cancel</button>
                            <button type="submit" class="btn-primary" wire:loading.attr="disabled" wire:target="save">Save SEO</button>
                        </div>
                    </div>
                </form>
            </div>
        </div>
    @endif
</div>
