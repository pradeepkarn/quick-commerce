import tailwindcss from '@tailwindcss/vite';
import laravel from 'laravel-vite-plugin';
import { local } from 'laravel-vite-plugin/fonts';
import { defineConfig, lazyPlugins } from 'vite-plus';

export default defineConfig({
    plugins: lazyPlugins(() => [
        laravel({
            input: [
                'resources/css/app.css',
                'resources/js/app.js',
                'resources/js/passkeys.js',
                // Preloaded on customer pages (partials/brand-fonts-preload), so they need manifest entries
                'resources/fonts/inter/inter-latin-400-normal.woff2',
                'resources/fonts/nunito/nunito-latin-700-normal.woff2',
            ],
            refresh: true,
            // Self-hosted WOFF2 only. With bunny() the plugin (3.2.0) wrote separate @font-face rules for WOFF2 and
            // WOFF over the same unicode-range, so browsers downloaded both formats of every weight.
            fonts: [
                local('Instrument Sans', {
                    variants: [400, 500, 600].map((weight) => ({
                        src: `resources/fonts/instrument-sans/instrument-sans-${weight}-normal.woff2`,
                        weight,
                    })),
                }),
                // The brand fonts (Inter, Nunito) are not here: they need latin + latin-ext files split by
                // unicode-range for the rupee sign, which local() can't express, and fontsource() also writes WOFF
                // faces. They are plain @font-face rules in resources/css/brand-fonts.css instead.
            ],
        }),
        tailwindcss(),
    ]),
    server: {
        cors: true,
        watch: {
            ignored: [
                '**/.agents/**',
                '**/.claude/**',
                '**/.cursor/**',
                '**/.junie/**',
                '**/storage/framework/views/**',
                '**/vendor/**',
            ],
        },
    },
});
