@props([
    'chosen' => null,
    'library',
    'label' => 'Share image',
    'help' => 'Shown when the page is shared on WhatsApp, Facebook or X. Best at 1200 × 630.',
])

{{--
    Share image picker for the SEO screens. The Livewire parent provides chooseImage(int $id), clearImage() and an
    $imageUpload property (WithFileUploads); uploads go into the content media library.
--}}
<div x-data="{ browsing: false }">
    <div class="flex items-baseline justify-between">
        <span class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">{{ $label }}</span>
        <button type="button" x-on:click="browsing = ! browsing" class="text-xs font-semibold text-sky-700 hover:text-sky-800 dark:text-sky-400">
            <span x-text="browsing ? 'Close library' : 'Choose from library'"></span>
        </button>
    </div>
    <p class="text-[11px] text-zinc-400">{{ $help }}</p>

    <div class="mt-2 flex items-center gap-3">
        @if ($chosen)
            <img src="{{ $chosen->webpUrl() ?? $chosen->url() }}" alt="{{ $chosen->alt_text }}"
                 class="h-16 w-28 rounded-md border border-zinc-200 object-cover dark:border-zinc-700" data-test="seo-image-chosen" />
            <div class="min-w-0 text-xs">
                <p class="truncate text-zinc-700 dark:text-zinc-300">{{ $chosen->filename }}</p>
                <p class="text-zinc-400">{{ $chosen->width }} × {{ $chosen->height }}</p>
                @if ($chosen->width && $chosen->width < 600)
                    <p class="text-amber-600 dark:text-amber-400">Small: shares may show it as a thumbnail only.</p>
                @endif
                <button type="button" wire:click="clearImage" class="mt-0.5 font-semibold text-red-600 hover:text-red-700 dark:text-red-400">Remove</button>
            </div>
        @else
            <p class="text-xs italic text-zinc-400">None: the page's own image or the default is used.</p>
        @endif
    </div>

    <div x-show="browsing" x-cloak class="mt-3 space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-800">
        <label class="block text-xs font-medium text-zinc-600 dark:text-zinc-400">
            Upload a new image (PNG, JPG or WebP, up to 5 MB)
            <input type="file" wire:model="imageUpload" accept=".png,.jpg,.jpeg,.webp"
                   class="mt-1 block w-full text-xs text-zinc-600 file:mr-3 file:rounded-lg file:border-0 file:bg-zinc-100 file:px-3 file:py-1.5 file:text-xs file:font-semibold file:text-zinc-800 dark:file:bg-zinc-800 dark:file:text-zinc-200" />
        </label>
        <div wire:loading wire:target="imageUpload" class="text-xs text-amber-600">Uploading…</div>
        @error('imageUpload') <p class="text-xs text-red-600 dark:text-red-400">{{ $message }}</p> @enderror

        @if ($library->isNotEmpty())
            <div class="grid grid-cols-4 gap-2 sm:grid-cols-6">
                @foreach ($library as $media)
                    <button type="button" wire:key="seo-media-{{ $media->id }}" wire:click="chooseImage({{ $media->id }})" x-on:click="browsing = false"
                            title="{{ $media->filename }} ({{ $media->width }} × {{ $media->height }})"
                            class="overflow-hidden rounded-md border {{ $chosen?->id === $media->id ? 'border-sky-500 ring-2 ring-sky-500' : 'border-zinc-200 hover:border-zinc-400 dark:border-zinc-700' }}">
                        <img src="{{ $media->webpUrl() ?? $media->url() }}" alt="{{ $media->alt_text }}" loading="lazy" class="aspect-video w-full object-cover" />
                    </button>
                @endforeach
            </div>
        @else
            <p class="text-xs text-zinc-400">The media library is empty.</p>
        @endif
    </div>
</div>
