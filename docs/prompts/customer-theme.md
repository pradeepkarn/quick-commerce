# Handover: a branded customer app whose theme admin can change

You are working on **WaahShop**, a quick-commerce monorepo at `D:\xampp\htdocs\sprynt`.

- Laravel 13 backend in `backend/`.
- Expo SDK 58 apps in `apps/customer`, `apps/seller` and `apps/rider`, styled with NativeWind 4.
- Shared packages in `packages/{types,api,brand,ui}`.

`main` is live at app.waahshop.com.

**Goal:** make the **customer app** look branded and polished, and let admin change its look (colours, logo, banners) **without a new store release**.

Build in three chunks: **A, then B, then C**. After each chunk, commit, then stop and report. Don't start the next chunk until the owner says so.

**Defaults the owner can change:**
- Customer app only; seller and rider stay as they are.
- No dark mode yet.
- The logo comes from the existing admin Branding page.

## Ground rules (read before touching code)

- **Never touch Khilauna:** `D:\xampp\htdocs\khilauna.com` is a separate project.
- **Commits:** commit at the end of each chunk. **Do not push** unless the owner says so.
- **Files you must not read or print:** never read `.env` files.
- **Backend checks:** run them from `backend/`.
  1. Delete `bootstrap/cache/config.php` first.
  2. Run `composer ci:check`. It runs Pint, PHPStan level 7 (keep it at 0 errors) and Pest, and all three must pass.
  - Tests use in-memory sqlite.
  - `MigrationIdentifierLengthTest` fails on index names longer than 64 characters; name long indexes yourself.
- **App checks:**
  - Run `npx tsc --noEmit` in `apps/customer`, and in `apps/seller` and `apps/rider` if you touch `packages/ui` or `packages/brand`.
  - Run `npx vitest run` in `packages/api`.
- **Formatting:**
  - Don't run Prettier on existing app files. Keep each file's quote style and its CRLF line endings.
  - New PHP files: run `vendor/bin/pint` on them.
- **Editing files:** in Git Bash, `sed` and `node -e` mangle backslashes, for example in `App\Models\...`. Use proper file edits.
- **Typed contract:** a changed or new endpoint needs all four of these:
  - its types in `packages/types/src/*.ts`;
  - `packages/types/src/endpoints.ts`;
  - `packages/api/src/meta.ts`;
  - a mock in `packages/api/src/mock/handlers.ts`, plus the endpoint count in `packages/api/test/mock-flow.test.ts`.
- **Original design.** Don't copy the look of Blinkit, Zepto, Instamart or any other app: no copied layouts, illustrations or icons. WaahShop gets its own style.
- **Test locally, never against live.** `.claude/launch.json` has `backend` (port 8000) and `customer-web-local` (port 8082). They run through `scripts/run-expo-local.js`, which ignores the app `.env` files (those point at live) and turns mock data off.
  - Run `php artisan migrate` on the local database after adding migrations.
  - The customer app needs a delivery spot in `localStorage` key `sprynt.spot`: `{location:{lat,lng},title,subtitle,storeId,storeName,etaMinutes,isOpen}`, using a real local store's ULID and `lat`/`lng`.
  - Check screens at mobile size (375×812). Take before and after screenshots of each screen you change.
- **Answers to the owner:** plain short English and tables. Be honest about what was and wasn't tested, especially anything not tried on a real phone.

## What exists today

| Part | Where | Notes |
|---|---|---|
| Brand colours | `packages/brand/brand.json` | primary (purple `#6C2BD9`, 50–900 shades), accent (lime `#C6F432`), ink, surface, success, warning, danger, veg, nonveg |
| Tailwind preset | `packages/brand/tailwind-preset.js` | Puts those colours into classes like `bg-primary`, `text-accent-700`. **Fixed when the app is built**, which is the problem to solve |
| JS colours | `colors` from `@sprynt/brand` | Used about **49 times** in `apps/customer/src` (mostly icon colours) and in `packages/ui` |
| App config | `GET /app/config`, `AppConfigController`, type `AppConfig` in `packages/types/src/app.ts` | Has brand name, support details, features and legal links. The customer app reads it with `queryKey: ['app-config']` |
| Admin branding | Settings → Branding (`resources/views/pages/admin/settings/⚡branding.blade.php`, `App\Branding\...`, `BrandingSetting` model) | Already has names and **logo uploads** (light and dark), with permission `branding.view` |
| Home screen | `apps/customer/src/app/(tabs)/home.tsx` | Flat purple header, search bar, category tiles with **placeholder images**, product rows, a plain spinner while loading |

## Chunk A: theme system and admin Appearance

### Backend

1. **Storage:** store the theme with the existing branding settings, or in a small `app_themes` table if that's cleaner. It holds:
   - `primary` and `accent` base colours (hex);
   - an optional `headerStyle`: `solid`, `gradient` or `pattern`;
   - the chosen logo (reuse the branding logos);
   - a `version` integer that goes up on every publish.
2. **Shades:** generate the 50–900 shades from each base colour on the server, the same way `brand.json` lays them out. Keep ink, surface, success, warning, danger, veg and nonveg fixed; **don't** let admin change them, because veg/non-veg marks are a legal meaning.
3. **Presets:** at least three:
   - "WaahShop Purple" (today's `brand.json` values);
   - "Fresh Green";
   - "Festive" (warm orange or red, original colours).
4. **Contrast check:**
   - Before publishing, check white text on `primary-500`/`600` and dark text on `accent`. Use WCAG AA: at least 4.5:1 for body text and 3:1 for large text and icons.
   - Refuse to publish if it fails, with a clear message.
5. **`GET /app/config` gains a `theme` block:**
   - `theme: { version, colors: { primary: {50..900, DEFAULT}, accent: {...} }, headerStyle, logo: { url, darkUrl } | null }`;
   - send `theme: null` when admin never set one, so the app uses `brand.json`;
   - update the type, endpoints, meta and mock.
6. **Admin page:** a new **Appearance** tab on Settings → Branding (or its own page under Settings), gated by the branding permission. It has:
   - preset buttons;
   - two colour pickers for custom colours;
   - a **live phone mockup** in HTML/CSS showing the header, search bar, a product card with an ADD button, and the bottom tabs in the chosen colours;
   - the contrast result;
   - **Publish** and **Reset to default** buttons.
   - Log publishes with `AdminActivityLogger`, as the branding page already does.
7. **Tests:**
   - Publishing saves and raises the version.
   - A low-contrast theme is refused.
   - `/app/config` returns the theme after publishing, and `theme: null` by default.
   - Generated shades have the right keys.
   - Only admins with the branding permission can publish.

### Customer app

1. **Colours that can change at runtime.** NativeWind 4 supports CSS variables, set with `vars()` from `nativewind`.
   - In the customer app's Tailwind config, `primary` and `accent` become variable-based colours, e.g. `'rgb(var(--color-primary-500) / <alpha-value>)'`, with the `brand.json` values as defaults.
   - Keep the existing class names (`bg-primary`, `text-primary-700`, ...) working, so screens don't need rewriting.
   - Do this in a way that doesn't change the seller and rider apps; they keep the plain preset.
2. **Theme provider:**
   - A `ThemeProvider` at the root (`apps/customer/src/app/_layout.tsx`) applies the variables.
   - It reads the **last saved theme** from storage first, so the app opens in the right colours with no purple flash.
   - It then fetches `/app/config` and, if `theme.version` changed, applies the new theme and saves it.
   - If the theme is missing or broken, it falls back to `brand.json`.
3. **`useTheme()` hook:** returns the current JS colours. Replace the customer app's `colors.primary...` / `colors.accent...` uses (icons, `ActivityIndicator`, the tab bar tint and so on) with it.
   - If `packages/ui` components hard-code brand colours, give them a way to take the theme, or a context, without breaking seller and rider.
4. **Logo:** show `theme.logo` in the home header when it's set. Otherwise show the brand name as today.
5. **Status bar and Android navigation bar** colours follow the theme.
6. **Splash and app icon stay** as built; say so in the report. They need a store build to change.

**Report for chunk A:**
- screenshots of the customer home screen in two different presets, switched from admin with no rebuild;
- check results;
- migrations that need a deploy.

## Chunk B: branded UI polish (after the owner approves A)

Use theme colours everywhere, never hard-coded hex. Screen by screen, with before and after screenshots:

1. **Home header:**
   - the logo or brand name;
   - the delivery-time pill;
   - the address, with the store switcher as today;
   - the search bar;
   - a subtle header treatment from `headerStyle` (gradient or a light brand pattern).
2. **Category tiles:** real images from the category data. Check whether the API already sends category images; if not, add an image field in admin categories and to the API. Use a tidy branded fallback, not the grey placeholder.
3. **Product card** (`packages/ui` `ProductCard`, customer usage):
   - clear price and struck-out MRP;
   - a discount tag;
   - a consistent veg/non-veg mark;
   - a stronger ADD button in the accent colour;
   - the stepper once something is in the cart.
4. **Skeleton loaders** instead of spinners on home, category, search and product.
5. **Empty states:** empty cart, no search results, no orders and no store nearby, each with a short friendly line and a simple original illustration or icon.
6. **Product page, cart, checkout and orders:** consistent spacing, corner rounding (use the preset's `rounded` scale), shadows and section headers.
7. **Accessibility:** keep text at the existing type scale and tap targets at least 44 px. Don't rely on colour alone for meaning.

## Chunk C: banners and seasonal themes (after the owner approves B)

1. **Admin home banners:**
   - Each has an image, an optional link (category, collection or product) and start/end dates.
   - They can be reordered.
   - Images are resized like product photos (`ProductImageResizer` pattern).
2. **API:** the customer home response includes active banners. The customer app shows a banner carousel under the search bar.
3. **Scheduled themes:** admin can schedule a theme, e.g. Festive from 20 Oct to 5 Nov. `/app/config` serves the scheduled theme inside its dates and the normal theme otherwise.
4. **Tests:** banner dates, ordering and the scheduled theme switch.

## When you finish each chunk

Report to the owner in a short table:

- what was built;
- which checks passed, with test counts;
- any migrations that need a deploy;
- before and after screenshots;
- what still needs testing on a real phone.

Then stop.
