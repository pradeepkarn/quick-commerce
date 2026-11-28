{{-- Live product cards for a line of [[product:UPID]] codes in a blog post (BlogPostService::renderBody) --}}
@props(['products', 'summaries'])

<div class="not-prose my-6 grid grid-cols-2 gap-3 sm:gap-4 {{ $products->count() >= 3 ? 'sm:grid-cols-3' : '' }}" data-test="blog-product-embed">
    @foreach ($products as $product)
        <x-product-card
            :product="$product"
            :summary="$summaries->get($product->id)"
            heading-tag="h3"
            sizes="(min-width: 768px) 240px, 50vw"
        />
    @endforeach
</div>
