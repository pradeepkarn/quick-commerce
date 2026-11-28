@props(['listing'])

{{-- "Handmade by …" on a product (docs/prompts/artisan-makers.md, A2): only while the module is on, for an approved
     link to an active maker shown as an artisan. Nothing otherwise. --}}
@php
    $makerLink = null;
    if ($listing && config('makers.enabled')) {
        $makerLink = \App\Makers\Models\MakerListing::with('maker')
            ->where('listing_id', $listing->id)->whereNotNull('approved_at')
            ->whereHas('maker', fn ($q) => $q->where('status', \App\Makers\Models\Maker::ACTIVE)->where('is_artisan', true))
            ->first();
    }
@endphp
@if ($makerLink)
    <span class="text-xs text-zinc-500">&middot;</span>
    <span class="text-xs text-zinc-500 dark:text-zinc-400" data-test="handmade-by">
        Handmade by
        @if ($makerLink->maker->slug && \Illuminate\Support\Facades\Route::has('makers.show'))
            <a href="{{ route('makers.show', $makerLink->maker->slug) }}" class="font-bold text-zinc-800 hover:underline dark:text-zinc-200">{{ $makerLink->maker->group_name ?: $makerLink->maker->name }}</a>
        @else
            <span class="font-bold text-zinc-800 dark:text-zinc-200">{{ $makerLink->maker->group_name ?: $makerLink->maker->name }}</span>
        @endif
        @if ($makerLink->maker->district || $makerLink->maker->state)
            , {{ $makerLink->maker->district ? $makerLink->maker->district.', ' : '' }}{{ $makerLink->maker->state }}
        @endif
    </span>
@endif
