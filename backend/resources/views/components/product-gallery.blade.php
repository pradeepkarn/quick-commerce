{{--
    Product photo gallery. One horizontal track of slides serves every screen: phones swipe it (dots show the
    position), desktops pick a photo by hovering or clicking the thumbnail strip and can hover the photo to zoom.
    Clicking a photo opens a full-screen viewer (arrows, swipe, Esc to close).

    Only the first photo loads eagerly (it is the page's largest image); the rest load as they come into view,
    and the full-screen copies only once the viewer opens.

    An approved product video (docs/prompts/product-videos.md, V2) is the second slide: its poster with a play
    button and the length. Nothing of the video downloads until it is tapped (preload="none"). Desktop plays it in
    place, phones open it full screen; it starts muted with controls. Moving to another slide pauses it.
--}}
@props([
    // ProductImage models, in display order
    'images',
    'title',
    // An approved, ready ProductVideo, or null
    'video' => null,
])

@php
    $images = collect($images)->values();
    $slides = $images->map(fn ($image, $i) => ['type' => 'image', 'image' => $image, 'photo' => $i + 1]);
    if ($video) {
        $slides->splice(min(1, $slides->count()), 0, [['type' => 'video', 'video' => $video]]);
    }
    $total = $slides->count();
    $photoCount = $images->count();
    $slideLabel = fn (array $slide, int $i) => $slide['type'] === 'video' ? 'video' : 'photo '.$slide['photo'].' of '.$photoCount;
@endphp

<div
    x-data="{
        active: 0,
        total: {{ max(1, $total) }},
        open: false,
        zoom: false,
        playing: false,
        origin: '50% 50%',
        pauseVideos() {
            this.playing = false;
            this.$root.querySelectorAll('video').forEach((v) => v.pause());
        },
        go(i, smooth = true) {
            const next = (i + this.total) % this.total;
            if (next !== this.active) this.pauseVideos();
            this.active = next;
            const track = this.$refs.track;
            track.scrollTo({ left: this.active * track.clientWidth, behavior: smooth ? 'smooth' : 'instant' });
        },
        sync() {
            const track = this.$refs.track;
            const next = Math.round(track.scrollLeft / track.clientWidth);
            if (next !== this.active) this.pauseVideos();
            this.active = next;
        },
        startZoom() {
            this.zoom = window.matchMedia('(hover: hover) and (min-width: 768px)').matches;
        },
        pan(event) {
            const box = event.currentTarget.getBoundingClientRect();
            this.origin = ((event.clientX - box.left) / box.width * 100) + '% ' + ((event.clientY - box.top) / box.height * 100) + '%';
        },
        playVideo(i) {
            if (! window.matchMedia('(min-width: 768px)').matches) {
                this.openViewer();
                this.$nextTick(() => this.$refs.viewerVideo?.play().catch(() => {}));

                return;
            }
            this.zoom = false;
            this.playing = true;
            this.$refs.trackVideo.play().catch(() => {});
        },
        openViewer() {
            this.pauseVideos();
            this.zoom = false;
            this.open = true;
            document.body.classList.add('overflow-hidden');
            this.$nextTick(() => {
                const viewer = this.$refs.viewer;
                viewer.scrollTo({ left: this.active * viewer.clientWidth, behavior: 'instant' });
                this.$refs.close.focus();
            });
        },
        closeViewer() {
            this.pauseVideos();
            this.open = false;
            document.body.classList.remove('overflow-hidden');
            this.go(this.active, false);
        },
        viewerGo(i) {
            const next = (i + this.total) % this.total;
            if (next !== this.active) this.pauseVideos();
            this.active = next;
            const viewer = this.$refs.viewer;
            viewer.scrollTo({ left: this.active * viewer.clientWidth, behavior: 'smooth' });
        },
        viewerSync() {
            const viewer = this.$refs.viewer;
            const next = Math.round(viewer.scrollLeft / viewer.clientWidth);
            if (next !== this.active) this.pauseVideos();
            this.active = next;
        },
    }"
    @keydown.escape.window="open && closeViewer()"
    @keydown.arrow-right.window="open && viewerGo(active + 1)"
    @keydown.arrow-left.window="open && viewerGo(active - 1)"
    class="md:flex md:items-start md:gap-3"
    data-test="product-gallery"
>
    <!-- Thumbnail strip (desktop): hover or click to show a photo -->
    @if ($total > 1)
        <div class="hidden shrink-0 flex-col gap-2 overflow-y-auto md:flex md:max-h-[34rem] md:w-16 lg:w-20 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
            @foreach ($slides as $i => $slide)
                <button
                    type="button"
                    @if ($slide['type'] === 'image') @mouseenter="go({{ $i }}, false)" @endif
                    @click="go({{ $i }}, false)"
                    :class="active === {{ $i }} ? 'border-amber-500 ring-1 ring-amber-500' : 'border-zinc-200 hover:border-zinc-400 dark:border-zinc-700'"
                    :aria-current="active === {{ $i }}"
                    aria-label="Show {{ $slideLabel($slide, $i) }}"
                    class="relative aspect-square w-full shrink-0 overflow-hidden rounded-lg border-2 bg-white p-1 transition dark:bg-zinc-900"
                >
                    @if ($slide['type'] === 'video')
                        @if ($slide['video']->posterUrl())
                            <img src="{{ $slide['video']->posterUrl() }}" alt="" width="80" height="80" decoding="async" loading="lazy" class="h-full w-full object-cover" />
                        @endif
                        <span class="absolute inset-0 flex items-center justify-center">
                            <span class="rounded-full bg-black/60 p-1.5 text-white">
                                <svg class="size-3.5" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.14v13.72a1 1 0 0 0 1.52.85l10.6-6.86a1 1 0 0 0 0-1.7L9.52 4.29A1 1 0 0 0 8 5.14Z" /></svg>
                            </span>
                        </span>
                    @else
                        <img src="{{ $slide['image']->url(320) }}" alt="" width="80" height="80" decoding="async" class="h-full w-full object-contain" />
                    @endif
                </button>
            @endforeach
        </div>
    @endif

    <div class="relative min-w-0 flex-1">
        <!-- Slides: swipe on phones; on desktop the strip moves them -->
        <div
            x-ref="track"
            @scroll.debounce.80ms="sync()"
            @mouseenter="startZoom()"
            @mouseleave="zoom = false"
            @mousemove="zoom && pan($event)"
            class="flex aspect-square w-full snap-x snap-mandatory overflow-x-auto overflow-y-hidden rounded-2xl border border-zinc-200 bg-white dark:border-zinc-800 dark:bg-zinc-900 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden"
        >
            @forelse ($slides as $i => $slide)
                @if ($slide['type'] === 'video')
                    <div class="relative h-full w-full shrink-0 snap-center overflow-hidden bg-black" data-test="gallery-video">
                        <video
                            x-ref="trackVideo"
                            src="{{ $slide['video']->url() }}"
                            @if ($slide['video']->posterUrl()) poster="{{ $slide['video']->posterUrl() }}" @endif
                            preload="none"
                            muted
                            playsinline
                            :controls="playing"
                            @ended="playing = false"
                            class="h-full w-full object-contain"
                            aria-label="Video of {{ $title }}"
                        ></video>
                        <button
                            type="button"
                            x-show="! playing"
                            @click="playVideo({{ $i }})"
                            aria-label="Play the video of {{ $title }}"
                            class="absolute inset-0 flex items-center justify-center"
                        >
                            <span class="flex items-center gap-2 rounded-full bg-black/65 py-2.5 pl-3 pr-4 text-sm font-semibold text-white shadow-lg">
                                <svg class="size-6" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.14v13.72a1 1 0 0 0 1.52.85l10.6-6.86a1 1 0 0 0 0-1.7L9.52 4.29A1 1 0 0 0 8 5.14Z" /></svg>
                                {{ $slide['video']->durationLabel() }}
                            </span>
                        </button>
                    </div>
                @else
                    <button
                        type="button"
                        @click="openViewer()"
                        aria-label="Open {{ $slideLabel($slide, $i) }} full screen"
                        class="h-full w-full shrink-0 snap-center overflow-hidden p-4 md:cursor-zoom-in"
                    >
                        <img
                            src="{{ $slide['image']->url(960) }}"
                            @if ($slide['image']->srcset())
                                srcset="{{ $slide['image']->srcset() }}"
                                sizes="(min-width: 1280px) 520px, (min-width: 768px) 45vw, 100vw"
                            @endif
                            @if ($slide['image']->width && $slide['image']->height)
                                width="{{ $slide['image']->width }}"
                                height="{{ $slide['image']->height }}"
                            @endif
                            alt="{{ $slide['photo'] === 1 ? $title : $title.' (photo '.$slide['photo'].')' }}"
                            class="h-full w-full object-contain transition-transform duration-150 ease-out"
                            :style="zoom && active === {{ $i }} ? `transform: scale(2); transform-origin: ${origin}` : ''"
                            @if ($i === 0) fetchpriority="high" @else loading="lazy" decoding="async" @endif
                        />
                    </button>
                @endif
            @empty
                <div class="h-full w-full shrink-0 p-4">
                    <img src="{{ asset('storage/products/placeholder.svg') }}" alt="{{ $title }}" class="h-full w-full object-contain" />
                </div>
            @endforelse
        </div>

        @if ($total > 1)
            <!-- Position (phones) -->
            <span class="pointer-events-none absolute right-3 top-3 rounded-full bg-black/60 px-2 py-0.5 text-[11px] font-semibold text-white md:hidden" x-text="`${active + 1} / ${total}`">1 / {{ $total }}</span>
            <div class="mt-3 flex justify-center gap-1.5 md:hidden">
                @foreach ($slides as $i => $slide)
                    <button
                        type="button"
                        @click="go({{ $i }})"
                        :class="active === {{ $i }} ? 'w-5 bg-amber-500' : 'w-2 bg-zinc-300 dark:bg-zinc-600'"
                        aria-label="Show {{ $slideLabel($slide, $i) }}"
                        class="h-2 rounded-full transition-all"
                    ></button>
                @endforeach
            </div>
        @endif
    </div>

    @if ($total > 0)
        <!-- Full-screen viewer -->
        <div
            x-show="open"
            x-cloak
            x-transition.opacity
            role="dialog"
            aria-modal="true"
            aria-label="Photos of {{ $title }}"
            class="fixed inset-0 z-50 flex flex-col bg-black"
        >
            <div class="flex items-center justify-between px-4 py-3 text-sm text-white">
                <span x-text="`${active + 1} / ${total}`"></span>
                <button x-ref="close" type="button" @click="closeViewer()" aria-label="Close" class="rounded-full p-2 hover:bg-white/10">
                    <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                </button>
            </div>

            <div x-ref="viewer" @scroll.debounce.80ms="viewerSync()" class="flex min-h-0 flex-1 snap-x snap-mandatory overflow-x-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                @foreach ($slides as $i => $slide)
                    <div class="flex h-full w-full shrink-0 snap-center items-center justify-center p-2 sm:p-6">
                        @if ($slide['type'] === 'video')
                            <video
                                x-ref="viewerVideo"
                                src="{{ $slide['video']->url() }}"
                                @if ($slide['video']->posterUrl()) poster="{{ $slide['video']->posterUrl() }}" @endif
                                preload="none"
                                muted
                                playsinline
                                controls
                                class="max-h-full max-w-full"
                                aria-label="Video of {{ $title }}"
                            ></video>
                        @else
                            <img
                                src="{{ $slide['image']->url(1280) }}"
                                @if ($slide['image']->srcset()) srcset="{{ $slide['image']->srcset() }}" sizes="100vw" @endif
                                alt="{{ $title }} (photo {{ $slide['photo'] }})"
                                loading="lazy"
                                decoding="async"
                                class="max-h-full max-w-full object-contain"
                            />
                        @endif
                    </div>
                @endforeach
            </div>

            @if ($total > 1)
                <button type="button" @click="viewerGo(active - 1)" aria-label="Previous" class="absolute left-3 top-1/2 hidden -translate-y-1/2 rounded-full bg-white/10 p-3 text-white hover:bg-white/20 sm:block">
                    <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M15.75 19.5L8.25 12l7.5-7.5" /></svg>
                </button>
                <button type="button" @click="viewerGo(active + 1)" aria-label="Next" class="absolute right-3 top-1/2 hidden -translate-y-1/2 rounded-full bg-white/10 p-3 text-white hover:bg-white/20 sm:block">
                    <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M8.25 4.5l7.5 7.5-7.5 7.5" /></svg>
                </button>

                <!-- Thumbnails under the photo -->
                <div class="flex justify-center gap-2 overflow-x-auto px-4 pb-4 pt-2 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                    @foreach ($slides as $i => $slide)
                        <button
                            type="button"
                            @click="viewerGo({{ $i }})"
                            :class="active === {{ $i }} ? 'border-amber-500' : 'border-transparent opacity-60 hover:opacity-100'"
                            aria-label="Show {{ $slideLabel($slide, $i) }}"
                            class="relative size-12 shrink-0 overflow-hidden rounded-md border-2 bg-white sm:size-14"
                        >
                            @if ($slide['type'] === 'video')
                                @if ($slide['video']->posterUrl())
                                    <img src="{{ $slide['video']->posterUrl() }}" alt="" loading="lazy" class="h-full w-full object-cover" />
                                @endif
                                <span class="absolute inset-0 flex items-center justify-center">
                                    <svg class="size-5 text-white drop-shadow" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.14v13.72a1 1 0 0 0 1.52.85l10.6-6.86a1 1 0 0 0 0-1.7L9.52 4.29A1 1 0 0 0 8 5.14Z" /></svg>
                                </span>
                            @else
                                <img src="{{ $slide['image']->url(320) }}" alt="" loading="lazy" class="h-full w-full object-contain" />
                            @endif
                        </button>
                    @endforeach
                </div>
            @endif
        </div>
    @endif
</div>
