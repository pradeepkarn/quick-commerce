@props(['video' => null, 'live' => null])

@use('App\Catalog\Enums\ProductVideoReview')
@use('App\Catalog\Enums\ProductVideoStatus')
@use('App\Catalog\Models\ProductVideo')

{{-- Product video (docs/prompts/product-videos.md). Needs the ManagesProductVideo trait on the Livewire page.
     $video is the seller's latest video; $live an older approved one customers still see while $video waits. --}}
<div class="space-y-2" data-test="product-video-field"
     @if ($video?->status === ProductVideoStatus::Processing) wire:poll.5s @endif>
    <label for="product-video" class="block text-sm font-medium text-zinc-700 dark:text-zinc-300">Product video (optional)</label>
    <p class="text-xs text-zinc-400">MP4, MOV or WebM, up to {{ ProductVideo::maxUploadMb() }} MB and {{ config('catalog.videos.max_seconds') }} seconds. Show the product in use. Our team checks each video before customers see it.</p>

    @if ($video)
        <div class="flex flex-wrap items-start gap-4 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
            @if ($video->isReady())
                <video src="{{ $video->url() }}" poster="{{ $video->posterUrl() }}" controls muted playsinline preload="none"
                       class="h-40 max-w-full rounded-md bg-black" data-test="product-video-preview"></video>
                <div class="space-y-1 text-xs text-zinc-600 dark:text-zinc-300">
                    @if ($video->review_status === ProductVideoReview::Approved)
                        <p class="font-semibold text-emerald-700 dark:text-emerald-400" data-test="product-video-approved">Approved · shown on the product page</p>
                    @elseif ($video->review_status === ProductVideoReview::Rejected)
                        <p class="font-semibold text-red-600 dark:text-red-400" data-test="product-video-rejected">Rejected: {{ $video->review_reason }}</p>
                        <p>Remove it or upload a better video.</p>
                    @else
                        <p class="font-semibold text-amber-700 dark:text-amber-400" data-test="product-video-pending">Waiting for review</p>
                        <p>Customers see it once our team approves it.</p>
                    @endif
                    <p>{{ $video->durationLabel() }} · {{ $video->width }}×{{ $video->height }} · {{ number_format(($video->size_bytes ?? 0) / 1048576, 1) }} MB</p>
                </div>
            @elseif ($video->status === ProductVideoStatus::Processing)
                <p class="text-xs text-zinc-600 dark:text-zinc-300" data-test="product-video-processing">
                    <span class="font-semibold">Processing your video…</span> This usually takes under a minute. You can carry on meanwhile.
                </p>
            @else
                <p class="text-xs text-red-600 dark:text-red-400" data-test="product-video-failed">
                    <span class="font-semibold">The video was not added.</span> {{ $video->error }}
                </p>
            @endif

            <button type="button" wire:click="removeVideo" wire:confirm="Remove this video?" data-test="product-video-remove"
                    class="ml-auto text-xs font-semibold text-red-600 hover:underline dark:text-red-400">Remove</button>
        </div>
    @endif

    @if ($live)
        <p class="text-xs text-zinc-500 dark:text-zinc-400" data-test="product-video-live-note">
            Customers still see your approved video ({{ $live->durationLabel() }}) until the new one is approved.
        </p>
    @endif

    <input wire:model="videoUpload" id="product-video" type="file" accept="video/mp4,video/quicktime,video/webm"
           class="block w-full text-xs text-zinc-500 file:mr-4 file:rounded-lg file:border-0 file:bg-zinc-100 file:px-4 file:py-2 file:text-xs file:font-semibold file:text-zinc-700 hover:file:bg-zinc-200 dark:file:bg-zinc-800 dark:file:text-zinc-300" />
    <div wire:loading wire:target="videoUpload" class="text-xs text-zinc-500">Uploading video… keep this page open.</div>
    @error('videoUpload') <p class="text-xs text-red-600 dark:text-red-400" data-test="product-video-error">{{ $message }}</p> @enderror
</div>
