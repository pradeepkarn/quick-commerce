{{--
    "Watch and shop" (docs/prompts/product-videos.md, V3): approved product videos as tall cards; a tap opens a
    full-screen player that swipes up and down (arrows on desktop) with the product's title, price, View product and
    Save to wishlist under each video.

    Only the posters load with the page (lazy). A video gets its file only when it is shown, and the next one only
    when it is about to be. The open video is in the address (#watch=<product id>), so Back closes the player and a
    shared link opens it. A video played for 2 seconds is reported to the page's videoPlayed() (Visitor insights).

    V3b: Like (everyone), Comment (signed-in customers; admin approves first) and Share (everyone) beside each
    video, through the page's reelLike() / reelComments() / reelComment() / reelDeleteComment() / reelShare().
--}}
@props([
    // ProductVideo models (approved, ready, product on sale) with product.buyBoxListing.variant loaded
    'videos',
    // ['counts' => [video id => [likes, shares, comments]], 'liked' => [video ids]] from ReelEngagementService
    'engagement' => null,
    // A product id to open at once (/watch/{product}: a shared reel link)
    'initial' => null,
])

@php
    $reels = collect($videos)->map(function ($video) {
        $product = $video->product;
        $upid = $product->buyBoxListing?->variant?->upid;

        // Its own page per reel, so WhatsApp / Facebook previews show this video's poster and title
        $shareUrl = fn (string $medium) => route('reels.watch', ['reel' => $product->id, 'utm_source' => 'share', 'utm_medium' => $medium]);
        $text = $product->title.' on '.brand_name();

        return [
            'id' => $product->id,
            'vid' => $video->id,
            'video' => $video,
            'share' => [
                'device' => $shareUrl('device'),
                'copy' => $shareUrl('copy'),
                'text' => $text,
                'links' => [
                    'whatsapp' => ['WhatsApp', 'https://wa.me/?text='.rawurlencode($text.' '.$shareUrl('whatsapp'))],
                    'facebook' => ['Facebook', 'https://www.facebook.com/sharer/sharer.php?u='.rawurlencode($shareUrl('facebook'))],
                    'x' => ['X', 'https://twitter.com/intent/tweet?text='.rawurlencode($text).'&url='.rawurlencode($shareUrl('x'))],
                    'email' => ['Email', 'mailto:?subject='.rawurlencode($text).'&body='.rawurlencode($shareUrl('email'))],
                ],
            ],
            'product' => $product,
            'url' => $upid ? route('product.show', ['slug' => $product->slug, 'upid' => $upid]) : null,
            'price' => $product->min_price !== null ? '₹'.number_format((int) $product->min_price / 100) : null,
            'mrp' => $product->buy_box_mrp && $product->buy_box_mrp > $product->min_price ? '₹'.number_format((int) $product->buy_box_mrp / 100) : null,
        ];
    })->filter(fn ($reel) => $reel['url'] !== null)->values();
@endphp

@if ($reels->count() >= 3)
    <section
        aria-labelledby="home-watch"
        class="max-w-7xl mx-auto px-4 sm:px-6 lg:px-8"
        data-test="home-watch-and-shop"
        x-data="{
            ids: @js($reels->pluck('id')->all()),
            vids: @js($reels->pluck('vid')->all()),
            counts: @js((object) ($engagement['counts'] ?? [])),
            liked: @js($engagement['liked'] ?? []),
            signedIn: @js(auth()->guard('web')->check()),
            panel: null,
            comments: [],
            commentsLoading: false,
            commentText: '',
            commentError: '',
            commentNote: '',
            copied: false,
            open: false,
            active: 0,
            muted: true,
            pushed: false,
            reported: {},
            init() {
                // A shared /watch/<id> link: show that reel; Back and Close then lead to the home page
                const initial = @js($initial !== null ? (int) $initial : null);
                if (initial !== null && this.ids.includes(initial)) {
                    history.replaceState(history.state, '', '/#watch=' + initial);
                }
                this.fromHash();
            },
            fromHash() {
                const match = location.hash.match(/^#watch=(\d+)$/);
                const index = match ? this.ids.indexOf(Number(match[1])) : -1;
                if (index >= 0 && ! this.open) {
                    this.show(index, false);
                } else if (index < 0 && this.open) {
                    this.pushed = false;
                    this.close();
                }
            },
            show(index, push = true) {
                this.active = index;
                this.open = true;
                document.body.classList.add('overflow-hidden');
                if (push) {
                    history.pushState(history.state, '', '#watch=' + this.ids[index]);
                    this.pushed = true;
                }
                this.$nextTick(() => {
                    const feed = this.$refs.feed;
                    feed.scrollTo({ top: index * feed.clientHeight, behavior: 'instant' });
                    this.play();
                    this.$refs.closeButton.focus();
                });
            },
            close() {
                this.panel = null;
                this.videos().forEach((v) => v.pause());
                this.open = false;
                document.body.classList.remove('overflow-hidden');
                if (this.pushed) {
                    this.pushed = false;
                    history.back();
                } else if (location.hash.startsWith('#watch=')) {
                    history.replaceState(history.state, '', location.pathname + location.search);
                }
            },
            videos() {
                return [...this.$refs.feed.querySelectorAll('video')];
            },
            // The shown video and the next one get their file; nothing else downloads
            load() {
                this.videos().forEach((v, i) => {
                    if ((i === this.active || i === this.active + 1) && ! v.getAttribute('src')) {
                        v.src = v.dataset.src;
                    }
                });
            },
            play() {
                this.load();
                this.videos().forEach((v, i) => {
                    v.muted = this.muted;
                    if (i === this.active) {
                        v.play().catch(() => {});
                    } else {
                        v.pause();
                    }
                });
            },
            sync() {
                const feed = this.$refs.feed;
                const index = Math.round(feed.scrollTop / feed.clientHeight);
                if (index !== this.active && index >= 0 && index < this.ids.length) {
                    this.active = index;
                    this.panel = null;
                    history.replaceState(history.state, '', '#watch=' + this.ids[index]);
                    this.play();
                }
            },
            step(delta) {
                const index = Math.min(this.ids.length - 1, Math.max(0, this.active + delta));
                this.$refs.feed.scrollTo({ top: index * this.$refs.feed.clientHeight, behavior: 'smooth' });
            },
            toggleSound() {
                this.muted = ! this.muted;
                this.videos().forEach((v) => (v.muted = this.muted));
            },
            fmt(n) {
                n = Number(n || 0);
                return n > 999 ? (Math.round(n / 100) / 10).toString().replace(/\.0$/, '') + 'k' : String(n);
            },
            count(vid, key) {
                return this.fmt((this.counts[vid] || {})[key]);
            },
            setCount(vid, key, n) {
                this.counts[vid] = { ...(this.counts[vid] || { likes: 0, shares: 0, comments: 0 }), [key]: n };
            },
            isLiked(vid) {
                return this.liked.includes(vid);
            },
            async like(vid) {
                const was = this.isLiked(vid);
                this.liked = was ? this.liked.filter((v) => v !== vid) : [...this.liked, vid];
                this.setCount(vid, 'likes', ((this.counts[vid] || {}).likes || 0) + (was ? -1 : 1));
                const result = await $wire.reelLike(vid);
                this.liked = result.liked ? [...new Set([...this.liked, vid])] : this.liked.filter((v) => v !== vid);
                this.setCount(vid, 'likes', result.likes);
            },
            async shareCounted(vid, medium) {
                this.setCount(vid, 'shares', await $wire.reelShare(vid, medium));
            },
            async share(vid, text, url) {
                if (navigator.share && window.matchMedia('(pointer: coarse)').matches) {
                    try {
                        await navigator.share({ title: text, url: url });
                        this.shareCounted(vid, 'device');
                    } catch (e) {}
                    return;
                }
                this.panel = this.panel === 'share' ? null : 'share';
            },
            async copyLink(vid, url) {
                try { await navigator.clipboard.writeText(url); } catch (e) {}
                this.copied = true;
                setTimeout(() => (this.copied = false), 1800);
                this.shareCounted(vid, 'copy');
            },
            async openComments(vid) {
                this.panel = 'comments';
                this.commentError = '';
                this.commentNote = '';
                this.commentsLoading = true;
                const result = await $wire.reelComments(vid);
                this.comments = result.comments;
                this.setCount(vid, 'comments', result.count);
                this.commentsLoading = false;
            },
            async postComment(vid) {
                if (! this.commentText.trim()) return;
                this.commentError = '';
                const result = await $wire.reelComment(vid, this.commentText);
                this.comments = result.comments;
                this.setCount(vid, 'comments', result.count);
                if (result.error) {
                    this.commentError = result.error;
                } else {
                    this.commentText = '';
                    this.commentNote = 'Thanks! Your comment shows to others once it is approved.';
                }
            },
            async deleteComment(vid, id) {
                const result = await $wire.reelDeleteComment(vid, id);
                this.comments = result.comments;
                this.setCount(vid, 'comments', result.count);
            },
            watched(event, id) {
                if (! this.reported[id] && event.target.currentTime >= 2) {
                    this.reported[id] = true;
                    $wire.videoPlayed(id);
                }
            },
        }"
        @popstate.window="fromHash()"
        @keydown.escape.window="open && (panel ? (panel = null) : close())"
        @keydown.arrow-down.window="open && ($event.preventDefault(), step(1))"
        @keydown.arrow-up.window="open && ($event.preventDefault(), step(-1))"
    >
        <div class="mb-4 sm:mb-5">
            <h2 id="home-watch" class="text-lg font-bold tracking-tight text-zinc-900 dark:text-white sm:text-2xl">Watch and shop</h2>
            <p class="mt-1 text-xs text-zinc-500 dark:text-zinc-400 sm:text-sm">See the lamps glow before you buy. Tap a video to watch.</p>
        </div>

        <ul class="-mx-4 flex snap-x gap-3 overflow-x-auto px-4 pb-2 sm:mx-0 sm:px-0 [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
            @foreach ($reels as $i => $reel)
                <li class="w-36 shrink-0 snap-start sm:w-44" data-test="reel-card">
                    <button type="button" @click="show({{ $i }})" aria-label="Watch the video of {{ $reel['product']->title }}"
                            class="group relative block aspect-[9/16] w-full overflow-hidden rounded-xl bg-zinc-900">
                        <img src="{{ $reel['video']->posterUrl() }}" alt="" loading="lazy" decoding="async"
                             class="h-full w-full object-cover transition group-hover:scale-105" />
                        <span class="absolute inset-0 bg-gradient-to-t from-black/70 via-transparent to-transparent"></span>
                        @if ($reel['product']->isPersonalised())
                            <x-personalise-badge class="absolute right-2 top-2" />
                        @endif
                        <span class="absolute left-2 top-2 flex items-center gap-1 rounded-full bg-black/60 px-2 py-0.5 text-[11px] font-semibold text-white">
                            <svg class="size-3" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="M8 5.14v13.72a1 1 0 0 0 1.52.85l10.6-6.86a1 1 0 0 0 0-1.7L9.52 4.29A1 1 0 0 0 8 5.14Z" /></svg>
                            {{ $reel['video']->durationLabel() }}
                        </span>
                        @if ($reel['price'])
                            <span class="absolute bottom-2 left-2 text-sm font-bold text-white">{{ $reel['price'] }}</span>
                        @endif
                    </button>
                    <a href="{{ $reel['url'] }}" wire:navigate class="mt-2 block">
                        <h3 class="line-clamp-2 text-xs font-semibold leading-snug text-zinc-900 hover:text-amber-600 dark:text-white sm:text-sm">{{ $reel['product']->title }}</h3>
                        <span class="mt-1 block text-xs font-semibold text-amber-600 dark:text-amber-400">View product →</span>
                    </a>
                </li>
            @endforeach
        </ul>

        <!-- Full-screen player -->
        <div x-show="open" x-cloak role="dialog" aria-modal="true" aria-label="Watch and shop videos"
             class="fixed inset-0 z-50 bg-black" data-test="reel-player">
            <div x-ref="feed" @scroll.debounce.120ms="sync()"
                 class="h-full snap-y snap-mandatory overflow-y-auto [scrollbar-width:none] [&::-webkit-scrollbar]:hidden">
                @foreach ($reels as $i => $reel)
                    <div class="relative flex h-full snap-start snap-always items-center justify-center">
                      <div class="relative h-full w-full sm:max-w-md">
                        <video data-src="{{ $reel['video']->url() }}" poster="{{ $reel['video']->posterUrl() }}"
                               preload="none" muted playsinline loop
                               @click="toggleSound()"
                               @timeupdate="watched($event, {{ $reel['id'] }})"
                               class="h-full w-full object-contain"
                               aria-label="Video of {{ $reel['product']->title }}"></video>

                        <!-- Like, comment, share -->
                        <div class="absolute bottom-40 right-2 z-10 flex flex-col items-center gap-4 text-white" data-test="reel-actions">
                            <button type="button" @click="like({{ $reel['vid'] }})" data-test="reel-like"
                                    :aria-pressed="isLiked({{ $reel['vid'] }}) ? 'true' : 'false'"
                                    :aria-label="isLiked({{ $reel['vid'] }}) ? 'Unlike' : 'Like'"
                                    class="flex flex-col items-center gap-0.5 text-xs font-semibold drop-shadow">
                                <span class="rounded-full bg-black/35 p-2.5">
                                    <svg class="size-7" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true"
                                         :class="isLiked({{ $reel['vid'] }}) ? 'fill-rose-500 stroke-rose-500' : 'fill-none'">
                                        <path stroke-linecap="round" stroke-linejoin="round" d="M21 8.25c0-2.485-2.099-4.5-4.688-4.5-1.935 0-3.597 1.126-4.312 2.733-.715-1.607-2.377-2.733-4.313-2.733C5.1 3.75 3 5.765 3 8.25c0 7.22 9 12 9 12s9-4.78 9-12Z" />
                                    </svg>
                                </span>
                                <span x-text="count({{ $reel['vid'] }}, 'likes')">{{ $engagement['counts'][$reel['vid']]['likes'] ?? 0 }}</span>
                            </button>
                            <button type="button" @click="openComments({{ $reel['vid'] }})" aria-label="Comments" data-test="reel-comment"
                                    class="flex flex-col items-center gap-0.5 text-xs font-semibold drop-shadow">
                                <span class="rounded-full bg-black/35 p-2.5">
                                    <svg class="size-7" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M12 20.25c4.97 0 9-3.694 9-8.25s-4.03-8.25-9-8.25S3 7.444 3 12c0 2.104.859 4.023 2.273 5.48.432.447.74 1.04.586 1.641a4.483 4.483 0 0 1-.923 1.785A5.969 5.969 0 0 0 6 21c1.282 0 2.47-.402 3.445-1.087.81.22 1.668.337 2.555.337Z" /></svg>
                                </span>
                                <span x-text="count({{ $reel['vid'] }}, 'comments')">{{ $engagement['counts'][$reel['vid']]['comments'] ?? 0 }}</span>
                            </button>
                            <button type="button" @click="share({{ $reel['vid'] }}, @js($reel['share']['text']), @js($reel['share']['device']))" aria-label="Share" data-test="reel-share"
                                    class="flex flex-col items-center gap-0.5 text-xs font-semibold drop-shadow">
                                <span class="rounded-full bg-black/35 p-2.5">
                                    <svg class="size-7" fill="none" viewBox="0 0 24 24" stroke-width="1.8" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 12 3.269 3.125A59.769 59.769 0 0 1 21.485 12 59.768 59.768 0 0 1 3.27 20.875L5.999 12Zm0 0h7.5" /></svg>
                                </span>
                                <span x-text="count({{ $reel['vid'] }}, 'shares')">{{ $engagement['counts'][$reel['vid']]['shares'] ?? 0 }}</span>
                            </button>
                        </div>

                        <!-- Share menu (computers and browsers without a share sheet) -->
                        <div x-show="panel === 'share' && active === {{ $i }}" x-cloak @click.outside="if (! $event.target.closest('[data-test=reel-share]')) panel = null" data-test="reel-share-menu"
                             class="absolute bottom-40 right-16 z-20 w-48 rounded-xl bg-white p-1.5 text-sm text-zinc-800 shadow-xl dark:bg-zinc-900 dark:text-zinc-100">
                            @foreach ($reel['share']['links'] as $medium => [$label, $href])
                                <a href="{{ $href }}" target="_blank" rel="noopener" @click="shareCounted({{ $reel['vid'] }}, '{{ $medium }}'); panel = null"
                                   class="block rounded-lg px-3 py-2 font-medium hover:bg-zinc-100 dark:hover:bg-zinc-800">{{ $label }}</a>
                            @endforeach
                            <button type="button" @click="copyLink({{ $reel['vid'] }}, @js($reel['share']['copy']))"
                                    class="block w-full rounded-lg px-3 py-2 text-left font-medium hover:bg-zinc-100 dark:hover:bg-zinc-800"
                                    x-text="copied ? 'Link copied' : 'Copy link'">Copy link</button>
                        </div>

                        <div class="pointer-events-none absolute inset-x-0 bottom-0 bg-gradient-to-t from-black/85 via-black/50 to-transparent px-4 pb-6 pt-16 pr-16">
                            <p class="line-clamp-2 text-sm font-semibold text-white">{{ $reel['product']->title }}</p>
                            @if ($reel['price'])
                                <p class="mt-1 text-sm text-white">
                                    <span class="font-bold">{{ $reel['price'] }}</span>
                                    @if ($reel['mrp']) <span class="ml-1 text-xs text-zinc-300 line-through">{{ $reel['mrp'] }}</span> @endif
                                </p>
                            @endif
                            <div class="pointer-events-auto mt-3 flex items-center gap-2">
                                <a href="{{ $reel['url'] }}" class="flex-1 rounded-xl bg-amber-500 px-4 py-2.5 text-center text-sm font-bold text-zinc-950 hover:bg-amber-400">View product</a>
                                <x-wishlist.heart :product-id="$reel['id']" variant="page" />
                            </div>
                        </div>
                      </div>
                    </div>
                @endforeach
            </div>

            <!-- Comments for the video on screen -->
            <div x-show="panel === 'comments'" x-cloak x-transition.opacity data-test="reel-comments"
                 class="absolute inset-x-0 bottom-0 z-20 mx-auto flex h-[62%] flex-col rounded-t-2xl bg-white text-zinc-900 shadow-2xl sm:max-w-md dark:bg-zinc-900 dark:text-zinc-100">
                <div class="flex items-center justify-between border-b border-zinc-200 px-4 py-3 dark:border-zinc-800">
                    <p class="text-sm font-bold">Comments <span class="font-normal text-zinc-500" x-text="'(' + count(vids[active], 'comments') + ')'"></span></p>
                    <button type="button" @click="panel = null" aria-label="Close comments" class="rounded-full p-1.5 hover:bg-zinc-100 dark:hover:bg-zinc-800">
                        <svg class="size-5" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
                    </button>
                </div>
                <div class="min-h-0 flex-1 space-y-3 overflow-y-auto px-4 py-3 text-sm">
                    <p x-show="commentsLoading" class="text-zinc-500">Loading…</p>
                    <p x-show="! commentsLoading && comments.length === 0" class="text-zinc-500">No comments yet. Be the first.</p>
                    <template x-for="c in comments" :key="c.id">
                        <div>
                            <p class="text-xs">
                                <span class="font-semibold" x-text="c.name"></span>
                                <span class="text-zinc-400" x-text="c.when"></span>
                                <span x-show="c.status !== 'approved'" class="ml-1 rounded bg-amber-100 px-1.5 py-0.5 text-[10px] font-semibold text-amber-800 dark:bg-amber-950 dark:text-amber-200" x-text="c.label"></span>
                            </p>
                            <p class="mt-0.5 whitespace-pre-line break-words" x-text="c.body"></p>
                            <button type="button" x-show="c.mine" @click="deleteComment(vids[active], c.id)" class="mt-0.5 text-[11px] font-semibold text-zinc-500 hover:text-red-600">Delete</button>
                        </div>
                    </template>
                </div>
                <div class="border-t border-zinc-200 p-3 dark:border-zinc-800">
                    <template x-if="signedIn">
                        <form @submit.prevent="postComment(vids[active])" class="space-y-1.5">
                            <div class="flex items-stretch gap-2">
                                <textarea x-model="commentText" rows="2" maxlength="300" placeholder="Add a comment…" aria-label="Your comment"
                                          class="min-w-0 flex-1 resize-none rounded-xl border border-zinc-300 bg-white px-3 py-2 text-sm dark:border-zinc-700 dark:bg-zinc-800"></textarea>
                                <button type="submit" class="flex shrink-0 items-center justify-center rounded-xl bg-amber-500 px-5 text-sm font-bold text-zinc-950 hover:bg-amber-400 disabled:opacity-50" :disabled="! commentText.trim()">Post</button>
                            </div>
                            <p x-show="commentError" x-text="commentError" class="text-xs text-red-600"></p>
                            <p x-show="commentNote" x-text="commentNote" class="text-xs text-emerald-700 dark:text-emerald-400"></p>
                            <p class="text-[11px] text-zinc-400">Comments show to others once approved. No links or phone numbers.</p>
                        </form>
                    </template>
                    <template x-if="! signedIn">
                        <button type="button" @click="$wire.reelSignIn(ids[active])" data-test="reel-sign-in"
                                class="w-full rounded-xl bg-amber-500 px-4 py-2.5 text-sm font-bold text-zinc-950 hover:bg-amber-400">Sign in to comment</button>
                    </template>
                </div>
            </div>

            <button x-ref="closeButton" type="button" @click="close()" aria-label="Close"
                    class="absolute right-3 top-3 rounded-full bg-black/50 p-2 text-white hover:bg-black/70">
                <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M6 18L18 6M6 6l12 12" /></svg>
            </button>
            <button type="button" @click="toggleSound()" :aria-label="muted ? 'Turn sound on' : 'Turn sound off'"
                    class="absolute left-3 top-3 rounded-full bg-black/50 p-2 text-white hover:bg-black/70">
                <svg x-show="muted" class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M17.25 9.75 19.5 12m0 0 2.25 2.25M19.5 12l2.25-2.25M19.5 12l-2.25 2.25m-10.5-6 4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z" /></svg>
                <svg x-show="! muted" class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M19.114 5.636a9 9 0 0 1 0 12.728M16.463 8.288a5.25 5.25 0 0 1 0 7.424M6.75 8.25l4.72-4.72a.75.75 0 0 1 1.28.53v15.88a.75.75 0 0 1-1.28.53l-4.72-4.72H4.51c-.88 0-1.704-.507-1.938-1.354A9.009 9.009 0 0 1 2.25 12c0-.83.112-1.633.322-2.396C2.806 8.756 3.63 8.25 4.51 8.25H6.75Z" /></svg>
            </button>

            <div class="absolute right-3 top-1/2 hidden -translate-y-1/2 flex-col gap-2 sm:flex">
                <button type="button" @click="step(-1)" :disabled="active === 0" aria-label="Previous video"
                        class="rounded-full bg-white/10 p-3 text-white hover:bg-white/20 disabled:opacity-30">
                    <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m4.5 15.75 7.5-7.5 7.5 7.5" /></svg>
                </button>
                <button type="button" @click="step(1)" :disabled="active === ids.length - 1" aria-label="Next video"
                        class="rounded-full bg-white/10 p-3 text-white hover:bg-white/20 disabled:opacity-30">
                    <svg class="size-6" fill="none" viewBox="0 0 24 24" stroke-width="2" stroke="currentColor" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="m19.5 8.25-7.5 7.5-7.5-7.5" /></svg>
                </button>
            </div>
        </div>
    </section>
@endif
