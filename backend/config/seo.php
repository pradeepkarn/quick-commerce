<?php

return [
    'sitemap_chunk_size' => (int) env('SEO_SITEMAP_CHUNK_SIZE', 10000),

    /*
     | Whether search engines may index the site.
     | false: every page says "noindex, nofollow", every response carries an X-Robots-Tag header and robots.txt
     |        blocks all crawling (staging, or before launch).
     | true:  indexing allowed, whatever APP_ENV is.
     | unset: allowed only when APP_ENV=production.
     */
    'indexing' => env('SEO_INDEXING'),
];
