# SEO admin — spec

Source of truth for the admin SEO module (branch `seo-admin`). Lets admins set the search-result title,
description, share image and indexing of storefront pages themselves, instead of only the wording built
in code. Builds on the SEO work merged on 2026-10-31.

## Current state (what we build on)

- Every storefront page component has a `seo(): SeoData` method; `AppServiceProvider` passes it to the
  layout as `$seo`, and `<x-seo-head>` prints title, description, canonical, robots, Open Graph,
  Twitter and JSON-LD. `SeoData::make()` sanitises (strips HTML, shortens descriptions to ~155 chars);
  `formattedTitle()` adds " - {site}" and keeps the tag within `TITLE_LIMIT` (60).
- `SeoData::indexingAllowed()` (config `seo.indexing` / `SEO_INDEXING`, else production only) forces
  `noindex, nofollow` everywhere when off.
- Editable today: only CMS pages (`content_pages.seo_title`, `seo_description`), in Admin → Pages.
- Generated in code today:
  - product (`product-show`): "{Brand} {Product title}", description from product description or
    highlights, share image = variant/primary photo;
  - category and vertical listings (`product-index` with `category` / `vertical`): name + fixed sentence;
  - all products (`/products`): fixed title and sentence; filtered/sorted/paged views are `noindex`;
  - seller store (`seller-show`): store name + fixed sentence;
  - home: CMS page's SEO fields, share image = first banner.
- Brand pages are `/products?brands[]=…`, a filtered view, so `noindex`. They get no SEO fields here.
- Admin has no product edit form: `admin.catalog.products` only reviews (QC approve/reject in a modal).
  Categories and verticals have create/edit modals; sellers have `admin.sellers-show`.
- Branding settings (`branding_settings`, `BrandingService`, cached as a primitive array) are
  per install, so each domain (khilauna, giftkidukan) has its own.
- Sitemap: `SitemapController` with cached sections (`pages`, `categories`, `sellers`, `products`) and
  `clearCache($section)` helpers.

## Base spec

- Per page, an admin can set: SEO title, meta description, share image, and "hide from search engines".
  Every field is optional; an empty field keeps today's generated value.
- Pages that can be edited: each product, category, vertical and seller store; the fixed pages
  "All products" and "Grievance officer". CMS pages keep their own fields in Admin → Pages.
- Site-wide settings: site description (the home page's fallback only; other pages never borrow it, since one
  description on many pages counts as duplicate), default share image, title patterns per page kind
  (product, category, vertical, seller store) with placeholders, and search engine verification codes
  (Google, Bing).
- While editing: a Google-style result preview and character counters (title ~60, description ~155),
  with the generated value shown as the placeholder so the admin sees what an empty field gives.
- A page hidden from search engines gets `noindex, follow` and leaves the sitemap.

## Decisions

1. Overrides live in one table owned by the SEO module, not as columns on catalogue tables:
   `seo_overrides` (`subject_type`, `subject_key`, `title`, `description`, `og_media_id` nullable FK to
   `content_media`, `noindex` bool, `updated_by`, timestamps), unique on (`subject_type`, `subject_key`).
   `subject_type` is one of `product`, `category`, `vertical`, `seller`, `route`; `subject_key` is the
   record id, or the route name for fixed pages (`products.index`, `grievance-officer`). Catalogue
   tables, the catalog import and seller product edits never touch it, so a re-import cannot wipe an
   admin's SEO text.
2. Precedence for each field: record override → title/description pattern for that page kind → today's
   generated value. With no overrides and empty patterns, every page renders exactly as now (tests pin
   this).
3. Resolution happens in one place: `SeoResolver::apply(SeoSubjectType $type, string|int $key, SeoData
   $default): SeoData` (SEO2 adds the pattern placeholders). Each page's `seo()` builds its default from
   `SeoDefaults` and passes it through; the admin editor reads the same `SeoDefaults` for its placeholders.
   Canonical, `ogType` and JSON-LD always stay generated; `SeoData::make()` sanitising still applies to
   admin text.
4. Patterns use placeholders only from a fixed list per kind, filled from data the page already loads:
   product `{title}` `{brand}` `{category}`; category/vertical `{name}` `{parent}`; seller `{store}`;
   all kinds `{site}`. Unknown placeholders are rejected on save. No price or stock placeholders: Google
   keeps snippets for weeks, so they would show stale prices.
5. Pages that must never be indexed (cart, checkout, account, orders, support, admin, seller area,
   filtered/sorted/paged listings) are not editable: the resolver only accepts the subject types and
   route names listed in decision 1, and `noindex` set in code always wins over an override.
6. Verification codes: one field each for Google (`google-site-verification`) and Bing (`msvalidate.01`).
   Accept only `[A-Za-z0-9_-]{1,100}` (admins paste the whole meta tag, so extract `content="…"` first).
   Printed escaped in `<x-seo-head>` on the home page only. No free-form head HTML or scripts anywhere.
7. Settings live in `seo_settings` (single row: `default_description`, `default_og_media_id`,
   `title_patterns` json, `description_patterns` json, `google_verification`, `bing_verification`),
   read through `SeoSettingsService` and cached as a plain array (forgotten on save).
8. Share images are picked from the content media library (`content_media`, upload via
   `MediaUploadService`, same PNG/JPG/WebP and 5 MB rules). `MediaUploadService::findMediaUsages()`
   also checks `seo_overrides` and `seo_settings`, so a used image cannot be deleted.
9. Saving an override clears what caches it: the matching sitemap section
   (`SitemapController::clearCache`) and, for `route:products.index`, nothing else (listings are not
   cached). Products, categories, verticals and sellers whose override sets `noindex` are left out of
   their sitemap section.
10. Input limits: title 120 characters, description 320 (both are shortened for output anyway); HTML is
    stripped on save. Activity log entry for every override and settings change (`seo.override_saved`,
    `seo.override_cleared`, `seo.settings_saved`) with old and new values.
11. Permissions `seo.view` and `seo.manage` (AdminPermissions, `permissions:sync`, RBAC route and
    Livewire action tests). The SEO buttons on other screens only show with `seo.manage`; the screens
    themselves keep their own permissions.

## Admin

- One shared Livewire component `seo-editor` (`subject_type`, `subject_key`): fields, counters, preview,
  share-image picker, noindex switch, "Reset to automatic" (deletes the override). Opened from:
  - Catalog → Products: "SEO" button in the review modal and on each row;
  - Catalog → Categories and Verticals: "SEO" button per row;
  - Sellers → seller page: "SEO" card for the store page;
  - SEO → Fixed pages.
- New admin section **SEO** (`/admin/seo`, `seo.view`):
  - Settings: default description, default share image, patterns per kind with a live example from a
    real record, verification codes;
  - Fixed pages: "All products", "Grievance officer";
  - Overrides: list of every page with custom SEO (type, name, which fields set, hidden or not, updated
    by/at), searchable, linking to the editor.
- Admin → Pages (CMS): an "SEO" button in the page builder edits the page's existing `seo_title` /
  `seo_description` with the same counters and preview (`<x-admin.seo-preview>`, `<x-admin.seo-counter>`).
  It saves to the draft; the live site shows it after the next Publish (the storefront reads the published
  version's snapshot). A dot on the button marks SEO changed since the last publish. (done, with SEO1)

## Module layout

- `app/SEO/`: `Models/SeoOverride`, `Models/SeoSetting`, `Services/SeoResolver`, `Services/SeoDefaults`
  (the automatic title/description per page kind),
  `Services/SeoSettingsService`, `Services/SeoOverrideService` (save/clear, cache and sitemap clearing,
  activity log), `Support/TitlePattern` (placeholder parsing and filling), `Enums/SeoSubjectType`.
- Views: `pages::admin.seo.*` and `components/admin/⚡seo-editor` (`<livewire:admin.seo-editor />`, opened with
  `$dispatch('open-seo-editor', { type, key })`).
- Storefront pages call only `SeoResolver`; catalogue code does not reference `app/SEO` models.

## Chunks

- SEO1: tables, models, `SeoResolver` with overrides (no patterns yet), wired into product, category,
  vertical, seller store and the two fixed pages; `seo-editor` with counters and preview; SEO buttons on
  products, categories, verticals, sellers; noindex + sitemap exclusion; Admin → SEO screen with the
  verification codes and the two fixed pages; permissions; tests (no-override output unchanged, precedence,
  noindex, sitemap, sanitising, permission checks). (done, not yet merged)
- SEO2: title/description patterns (applied inside `SeoDefaults`, so pages and editor placeholders follow
  them), site description and default share image, per-record share image (`<x-admin.seo-image-field>`,
  `PicksShareImage`) and media-usage protection, "Pages with custom SEO" list. Settings cache key is versioned
  (`seo.settings.v2`) so an install that cached SEO1's shape reads a fresh array. (done)
- Later: brand landing pages (`/brands/{slug}`, indexable) with their own SEO; redirects manager for
  changed product/category URLs; bulk edit by CSV.
