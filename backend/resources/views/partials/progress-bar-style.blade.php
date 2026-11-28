{{--
    Page loading bar (Livewire navigate): the four petal colours of the logo (docs/brand-theme.md: sunshine yellow,
    coral, leaf green, sky blue) sliding along it while a page loads.
    Kept in the page head, not in app.css, so it needs no asset build. Livewire adds its own one-colour style
    (config/livewire.php) after this one; the `html` in front makes these rules win. The moving background must
    not be !important, or the animation could not change it.
--}}
<style>
    html #nprogress .bar {
        height: 3px;
        background-color: transparent;
        background-image: linear-gradient(90deg, #feba04, #fe6448, #8ad459, #3fb5eb, #feba04, #fe6448, #8ad459, #3fb5eb, #feba04);
        background-size: 200% 100%;
        background-repeat: repeat-x;
        animation: page-loading-colours 1.2s linear infinite;
    }

    html #nprogress .peg {
        box-shadow: 0 0 10px #fe6448, 0 0 5px #fe6448;
    }

    @keyframes page-loading-colours {
        from { background-position: 100% 0; }
        to { background-position: 0 0; }
    }

    @media (prefers-reduced-motion: reduce) {
        html #nprogress .bar { animation: none; }
    }
</style>
