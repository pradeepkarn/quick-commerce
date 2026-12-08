# Handover: chunk C, home banners and scheduled themes for the WaahShop customer app

You're working in the WaahShop quick-commerce monorepo at `D:\xampp\htdocs\sprynt`:

- **Backend:** Laravel 13, in `backend/`.
- **Customer app:** Expo, in `apps/customer`.
- **Shared types and API:** `packages/types` and `packages/api`.

**Read `docs/prompts/customer-theme.md` first.** Its "Ground rules" and "When you finish each chunk" sections apply in full:

- never touch Khilauna;
- don't read `.env` files;
- commit at the end, **don't push**;
- keep quotes and CRLF line endings, and don't run Prettier on existing app files;
- run `vendor/bin/pint` on new PHP files;
- test locally only, never against live;
- the design must be original.

Chunk A (runtime theme) and chunk B (branded UI) are live on `main`. This chunk adds two things:

1. home banners that admin manages;
2. themes that admin can schedule for a date range.

## Reuse what already exists (check each before building)

**The app contract already has banners.**
- `packages/types/src/home.ts` defines a home section `{ type: 'banners'; id; items: { image: Image; link: Link }[] }`.
- `Link` covers `category`, `product`, `search`, `collection` and `url`.
- The customer app already draws it: `Banners` in `apps/customer/src/components/HomeSections.tsx`, a horizontal snap carousel.
- The backend never sends it yet. `CatalogQueryService::home()` in `backend/app/Catalog/Services/CatalogQueryService.php` only builds `categoryGrid` and `productRail` sections.
- So the API needs **no new endpoint and no type change**: add a `banners` section to `home()`, placed first.

**Images: use the content media library.**
- `App\Content\Services\MediaUploadService::upload()` saves to `content_media`.
- `ContentMediaResizer` makes WebP sizes.
- Banner images should be `content_media` rows. Don't add a new resize pipeline.
- Check how `MediaUploadService::findMediaUsages()` works and make banners count as a usage, so an image in use can't be deleted from the media library.

**Themes: extend the existing service.**
- `App\Branding\Services\AppThemeService`: `activeTheme()`, `forAppConfig()`, `publish()`, `resetToDefault()` and `checkContrast()`.
- The admin Appearance tab is in `backend/resources/views/pages/admin/settings/⚡branding.blade.php`.
- The contrast gate and the accent-on-header note must apply to scheduled themes too.

## Part 1: home banners

**Table `app_banners`** (new migration; name any long index yourself, at most 64 characters). Columns:
- `content_media_id`;
- `alt_text`;
- `link_type` (`category` | `product` | `search` | `collection` | `url` | `none`);
- `link_value`;
- `starts_at` and `ends_at`, both nullable;
- `sort_order`;
- `is_active`;
- the admin who last changed it;
- timestamps.

**Admin page** under Content (next to Pages), protected by an existing content-management permission:
- list banners with thumbnail, link, dates, status and order;
- add or edit: upload an image, then pick a link;
  - for a category or product, choose from a searchable list, not a typed ID;
  - URLs must be `https` only;
- move up/down to reorder;
- active/inactive toggle; delete with confirm.

Show the recommended image size, a wide 20:9 shape (for example 1200×540), and warn when an upload is far off that shape.

**API:** in `home()`, add `{ type: 'banners', id: 'banners', items: [...] }` as the first section when at least one banner is live. A banner is live when:
- it is active;
- `starts_at` is empty or in the past;
- `ends_at` is empty or in the future.

Order by `sort_order`, at most 8. Each item:
- `image`: use the same shape and URL style as other API images (the resized WebP size suited to a phone);
- `link`: in the app's `Link` shape;
- `none` becomes a link the app ignores. Check how `openLink` handles it, and change the app only if it must.

Skip banners whose category or product link points to something hidden or not in the shopper's store, rather than sending a dead link.

**Mock:** add a `banners` section to the home mock in `packages/api/src/mock/handlers.ts` so the mock app shows the carousel.

**Customer app polish** (small; the carousel exists):
- rounded corners using the theme scale;
- a light skeleton while loading;
- page dots under the carousel in `primary`;
- `accessibilityLabel` from `alt_text`.

Don't auto-scroll.

## Part 2: scheduled themes

Add nullable `starts_at` and `ends_at` to `app_themes`, in a new migration. Don't edit the old one.

**Admin, Appearance tab:** a "Schedule a theme" form:
- primary and accent colours, header style, start and end date;
- the same presets, live preview and contrast gate as publishing.

Below it, a list of upcoming and past scheduled themes with delete. Refuse a schedule that overlaps another scheduled theme, with a plain message.

**Which theme the app gets** (`forAppConfig()`), in this order:
1. a scheduled theme whose dates include now;
2. otherwise the normal active theme (`is_active`, as today);
3. otherwise `null` (app defaults).

`publish()` and `resetToDefault()` must only affect the normal theme, never scheduled ones.

**Version:** the app caches the theme by `version`. Every scheduled theme gets its own version number from the same counter as `publish()`, so the app sees a change when a schedule starts and when it ends.

Dates are entered and shown in IST (`Asia/Kolkata`) and stored in UTC. Check what the app's config timezone is and say so in the report.

## Tests (Pest; keep PHPStan at 0)

- **Banner live rules:** before start, inside the window, after end, inactive, no dates.
- **Banner order and limit:** `sort_order` respected, at most 8.
- **Banner links:** a hidden product or category is skipped; `url` must be https.
- **Admin:** create, reorder, toggle, delete; refused without the permission.
- **Scheduled theme:**
  - served inside its dates and the normal theme outside them;
  - overlap refused;
  - the contrast gate applies;
  - `publish()` and `reset` leave schedules alone;
  - the version changes when a schedule starts.
- Use `Carbon::setTestNow()` for every date test.

## How to test locally

- Run `php artisan migrate`, then start the `backend` and `customer-web-local` previews.
- Admin login: local test account only.
- Add two banners: one linking to a category, one to a product.
  - Check the customer home at 375×812 (carousel first, dots, taps open the right screen).
  - Set one banner's end date in the past and check it disappears.
- Schedule Festive from yesterday to tomorrow and check the app turns orange. Clear `localStorage` key `sprynt.theme`, then reload.
- Move the schedule into the future and check the app goes back to the normal theme.
- Clean up: remove your test banners and schedules, and reset the theme.

## Not in this chunk

- Auto-scrolling carousels.
- Per-store or per-city banners.
- Banner click analytics.
- Push notifications.
- Any change to the web storefront page builder.

## Report

Use the table described in the main prompt:

- what was built;
- checks with test counts;
- **migrations that need a deploy (there will be two)**;
- screenshots of the admin pages, the home carousel and a scheduled theme;
- what still needs a real phone (carousel swipe feel, dots, tapping banners).

Then stop.
