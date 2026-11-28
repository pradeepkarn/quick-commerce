# Redirects and a 404-free site

Old addresses keep working: a page that is not found is checked against the redirects before the 404 page is
shown, and every address that still fails is logged so an admin can point it somewhere. Google moves an old page's
ranking to its new address when it gets a permanent (301) redirect.

## Why now

Google Search Console (2026-11-09) lists 72 addresses returning 404, all from earlier versions of the site
(saved in `database/data/gsc-404-2026-11-09.txt`):

- `/shop/products/<name>-gkd1006` and `-khl1004`: old product pages (25);
- `/products/giftkidukan-…`: product pages from an earlier version of this app (22);
- `/shop/products?category=soft-toys&page=2`, `/shop`: old list pages (15);
- `/blogs/<name>`: old blog posts (7);
- `/index.html`, `/about`, `/faq`, and `/contact`, `/auth` (shown as noindex): old site pages.

## How a request is handled

Only for a GET that would end in 404 (unknown route, or a model not found):

1. **Admin redirects** (`seo_redirects`): exact path with its query, then the same without `page`/`utm_*`
   tracking parameters, then the path alone. 301 (permanent), 302 (temporary) or 410 (gone: tell Google to
   drop it). Each hit is counted.
2. **Built-in rules for old addresses** (`App\SEO\Redirects\LegacyUrlRules`): site pages, old list pages to the
   matching category or vertical, old blog posts to the post with the same address or the blog, old product
   pages to a product search for the words in their address (R2 replaces this with the matched product).
3. Otherwise the normal 404 page, and the address is logged (`seo_not_found_logs`: hits, first and last seen,
   last referrer). Obvious attack probes (`.env`, `wp-admin`, `.php` files…) and file requests are not logged.

Admin redirects win over built-in rules, so any rule can be overridden. Targets are site paths (`/pages/about-us`)
or full URLs. A redirect never points to itself, and chains are not followed.

A product whose name changed already redirects: `/{any-name}/p/{product code}` goes to the current address.

## Admin → SEO → Redirects

- Redirects: search, add, edit, switch off, delete; status, hits, last hit. A "test an address" box shows what
  happens to any URL.
- Not found log: addresses still failing, most hits first, with "Redirect" (form filled with the address) and
  "Ignore". Creating a redirect marks the log entry resolved.
- Permissions: `seo.view` to see, `seo.manage` to change.

## Phases

- **R1** (branch `seo-redirects-r1`): tables, resolver in the 404 handler, built-in rules, 404 log, admin page.
- **R2** (branch `seo-redirects-r2`), as built: `App\SEO\Redirects\ProductMatcher` sends an old product address
  to the product itself: an exact match with a product's current address first (the earlier `/products/{slug}`
  pattern), then by distinctive words of the name (old codes like `gkd1006` do **not** match today's SKUs, checked
  2026-11-10). Products on sale win ties; a code-like word keeps its name (`sukuna765` → sukuna); only a clear
  winner is used, otherwise the address goes to a search showing all the candidates. Matches are cached for a day.
  `php artisan seo:check-addresses [file] [--only-404]` reports where a list of addresses goes (read-only);
  on the 2026-11-09 Search Console list: 27 exact product, 26 other pages, 19 searches, 0 still 404. The
  Not found tab suggests a product for new broken addresses ("Use suggestion"). After deploying, click
  **Validate fix** on Search Console's "Not found (404)" group.
