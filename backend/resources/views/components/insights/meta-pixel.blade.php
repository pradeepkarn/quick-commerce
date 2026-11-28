{{-- Meta Pixel (App\Insights\MetaPixel): only with a Pixel ID set and the visitor's "Allow". In the body, so it runs on
     every page, also after wire:navigate; init happens once per tab. Events recorded since the last page go with this one. --}}
@php
    $metaPixel = app(\App\Insights\MetaPixel::class);
    $metaPixelId = $metaPixel->pixelIdForVisitor();
@endphp
@if ($metaPixelId)
    <script data-test="meta-pixel">
        (function () {
            if (!window.fbq) {
                !function(f,b,e,v,n,t,s){if(f.fbq)return;n=f.fbq=function(){n.callMethod?
                n.callMethod.apply(n,arguments):n.queue.push(arguments)};if(!f._fbq)f._fbq=n;n.push=n;n.loaded=!0;n.version='2.0';
                n.queue=[];t=b.createElement(e);t.async=!0;t.src=v;s=b.getElementsByTagName(e)[0];
                s.parentNode.insertBefore(t,s)}(window, document,'script','https://connect.facebook.net/en_US/fbevents.js');
            }
            if (window.__khPixel !== @js($metaPixelId)) {
                fbq('init', @js($metaPixelId));
                window.__khPixel = @js($metaPixelId);
            }
            fbq('track', 'PageView');
            @foreach ($metaPixel->pull() as $pixelEvent)
                fbq('track', @js($pixelEvent['event']), @js((object) $pixelEvent['params'])@if ($pixelEvent['id']), { eventID: @js($pixelEvent['id']) }@endif);
            @endforeach
        })();
    </script>
@endif
