# Handover: build T4 (store photos and note) and T5 (Something wrong?)

You are working on **WaahShop**, a quick-commerce monorepo at `D:\xampp\htdocs\sprynt`.

- Laravel 13 backend in `backend/`.
- Expo apps in `apps/customer`, `apps/seller` and `apps/rider`.
- Shared packages in `packages/{types,api,brand,ui}`.

`main` is live at app.waahshop.com. The owner deploys it with `sudo bash deploy/update.sh`.

Read the spec first: `docs/prompts/catalogue-templates.md`, sections **3. Store photos and note** and **4. Suggest a correction**, plus the build-order table. T1 and T6 are built. Parts A–C from `docs/prompts/catalogue-fixes-abc.md` are built too.

Build **T4 first, then T5**. Each one is a separate chunk: build it, test it, commit it, then stop and report.

## Ground rules (read before touching code)

- **Never touch Khilauna:** `D:\xampp\htdocs\khilauna.com` is a separate project.
- **Commits:** commit at the end of each chunk. **Do not push** unless the owner says so.
- **Files you must not read or print:**
  - Never read `.env` files.
  - Never put API keys in code or in the app.
- **Backend checks:** run them from `backend/`.
  1. Delete `bootstrap/cache/config.php` first.
  2. Run `composer ci:check`. It runs Pint, PHPStan level 7 and Pest, and all three must pass.
  - PHPStan must stay at 0 errors.
  - Tests use in-memory sqlite.
- **App checks:** run `npx tsc --noEmit` in each app you change. In `packages/api`, run its tests too.
- **Seller app style:** the seller app files are **not Prettier-formatted**.
  - Never run Prettier on existing files.
  - Keep single quotes, long lines and CRLF line endings.
- **Editing files:** in Git Bash, `sed` and `node -e` mangle backslashes, for example in `App\Models\...`. Use proper file edits instead.
- **Typed contract:** every new endpoint needs all four of these:
  - a type in `packages/types/src/endpoints.ts` (plus its types in `seller.ts` or `customer.ts`);
  - an entry in `packages/api/src/meta.ts`;
  - a mock handler in `packages/api/src/mock/handlers.ts`;
  - an updated endpoint count in `packages/api/test/mock-flow.test.ts`.
- **Uploading photos from the app:** Expo SDK 58's global fetch cannot send React Native `{uri, name, type}` FormData parts.
  - Copy the pattern in `apps/seller/src/components/SnapToAdd.tsx`: `new File(uri)` from `expo-file-system`, then a part object with `bytes: () => file.bytes()`.
  - Shrink photos with `expo-image-manipulator` to about 1,600 px before upload.
- **Keyboard handling:** new seller screens with text inputs must use `useKeyboardLift` / `useSheetLift` from `apps/seller/src/lib/keyboard.ts`. This stops the keypad hiding inputs.
- **Tenancy:**
  - Listings use the `MerchantScope` global scope.
  - Seller API routes live in `backend/routes/api/seller.php`.
  - Seller listing endpoints are in `app/Http/Controllers/Api/V1/Customer/SellerController.php`, with the logic in `app/Catalog/Services/SellerCatalogService.php`.
- **Admin:**
  - Admins use their own `admins` table and `admin` guard.
  - Admin pages are Livewire 4 single-file pages in `resources/views/pages/admin/...`.
  - Copy `⚡photo-reads.blade.php` for structure: use `#[Computed]`, not `with()`.
  - Add the nav link in `layouts/admin.blade.php`, gated with the right permission, e.g. `can:catalog.qc`.
- **Dates:** the app uses CarbonImmutable, so type dates with `\Carbon\CarbonInterface`.
- **Answers to the owner:** plain short English and tables. Be honest about what was tested and what wasn't, especially anything not tried on a real phone.

## T4: store photos and a store note on a listing

**What it does:** a store can add **up to 3 of its own photos** and a **note of up to 80 characters** (e.g. "Chilled", "Local favourite") to its own listing.

- The customer app shows the store's photos first, then the catalogue photos, and the note under the price.
- There is no admin check before they go live.
- Admin can remove a store photo.

### Backend

1. **Migrations:**
   - `listing_photos` table: id, listing_id (FK, cascade on delete), path, sort_order, timestamps, `removed_by_admin_id` nullable plus `removed_at` (or soft deletes; choose one and keep it simple).
   - `note` column on `listings`: nullable string, 80 characters.
2. **Model:** `ListingPhoto`, plus a `photos()` relation on `Listing`. Reuse the URL and thumbnail logic from `ProductImage::url()`, so photos resize the same way.
3. **Endpoints** (seller, `seller.can:manage_catalog`, must be the seller's own listing):
   - `POST /seller/listings/{id}/photos`
     - Multipart, `photos[]` jpg/png/webp, 8 MB max each.
     - Reject anything that would take the listing past 3 photos, with a 422 that says so.
   - `DELETE /seller/listings/{id}/photos/{photoId}`
   - `PATCH /seller/listings/{id}` already exists: add `note` (nullable, max 80, trimmed; empty means null).
4. **Resources:** `SellerListingResource` gets `note` and `photos: [{id, url, thumbUrl}]`.
5. **Customer API:**
   - Find where the customer product page and the store's product data are built (`CatalogController` and `CatalogQueryService`).
   - When a product is shown for a specific store's listing:
     - images = that store's photos first, then the catalogue images;
     - add `storeNote`.
   - Update the customer types, the mocks and the customer app to match.
6. **Admin:**
   - Add a "Store photos" page under catalog, listing the latest store photos with store name and product.
   - It needs a "Remove" button. Removing deletes the file, or marks the photo removed so it no longer shows.
7. **Tests:**
   - Adding up to 3 photos works; the 4th is refused.
   - Another seller can't add to or delete from your listing.
   - The note is saved and trimmed, and over 80 characters is refused.
   - The customer API shows the store's photos first, then the catalogue ones, plus the note.
   - Admin removal hides the photo.
   - A seller without `manage_catalog` is refused.

### Seller app

- On the listing edit sheet in `apps/seller/src/app/products.tsx` (or wherever a listing is edited):
  - a **"Your photos (optional)"** row with up to 3 thumbnails, an add button (camera or gallery) and remove;
  - a **"Note for customers"** input with an 80-character counter.
- Copy the picker and shrink code from `SnapToAdd.tsx`.

### Customer app

- The product screen (`apps/customer/src/app/product/...`) shows the store's photos first in the gallery, and the note under the price in small text.

**T4 status: built (a469f9e), store photo resizing added (340a2b2), tested locally end to end.**

## Before T5: what T4 taught us

- **Uploaded photos need resizing.** Any new photo model must make the same small WebP copies as product photos. See `ListingPhoto` and `ResizeListingPhotoJob`, which reuse `ProductImageResizer`. T5 has no uploads, so this is just for reference.
- **Test locally, never against live.** `.claude/launch.json` has `backend` (port 8000), `seller-web-local` (8084) and `customer-web-local` (8082). They run through `scripts/run-expo-local.js`, which ignores the apps' `.env` files (those point at app.waahshop.com).
  - The local database needs `php artisan migrate` after you add migrations.
  - Queued jobs only run locally if you run `php artisan queue:work --stop-when-empty`.
- **Admin pages that use `confirm()`** are fine, but say in your report that removal asks for confirmation.

## T5: "Something wrong?" correction reports

**What it does:** on any catalogue product, a seller taps **"Something wrong?"**, picks what is wrong and writes a line.

- The choices are: name, size, photo, barcode, veg mark, other.
- Admin fixes the product once, so every store benefits.
- The seller sees "Fixed" or "Not changed" with the admin's note.

### Backend

1. **Migration:** `catalogue_reports` table with:
   - id, product_id (FK), product_variant_id (nullable FK), seller_profile_id, user_id;
   - `field` (enum string: name, size, photo, barcode, veg_mark, other);
   - `message` (max 300);
   - `status`: open, fixed or not_changed;
   - `admin_note` (nullable), `resolved_by_admin_id` (nullable FK admins), `resolved_at`, timestamps.
2. **Endpoints** (seller, `seller.can:manage_catalog`):
   - `POST /seller/catalogue/{productId}/reports` with `{field, message, variantId?}`.
     - Allow only one open report per seller, product and field. A duplicate returns 422 with a clear message.
     - Add a light throttle, e.g. 10 per minute.
   - `GET /seller/catalogue/reports`: the seller's own reports, newest first, paginated with a cursor like the other seller lists. Each row has the product title, thumbnail, field, message, status and admin note.
3. **Admin page:** "Catalogue reports" (`can:catalog.qc`).
   - Shows open reports first, filterable by status.
   - Each row has the product (linked to the existing admin product page), store, field, message and date.
   - Buttons: **Mark fixed** and **Not changed**, each with an optional note. The admin fixes the product itself on the existing product page.
   - Show the open count on the nav link if that's easy.
4. **Tests:**
   - A seller can report; a duplicate open report is refused.
   - A seller sees only their own reports.
   - Admin resolves a report and the seller then sees the status and note.
   - A seller without `manage_catalog` is refused.
   - Reporting a product that doesn't exist returns 404.

### Seller app

- Add a **"Something wrong?"** link where a seller sees a catalogue product they didn't create:
  - the scan result / `BarcodeMatchCard`;
  - the "Add from catalogue" screen;
  - the listing edit sheet.
- It opens a small sheet: field chips, a message box (300-character counter) and Send. Use `useSheetLift`.
- Add a **"My reports"** screen, reachable from the products screen or settings. It shows each report's status badge (Open / Fixed / Not changed) and the admin's note.

## When you finish each chunk

Report to the owner in a short table:

- what was built;
- which checks passed, with test counts;
- any migrations that need a deploy;
- what still needs testing on a real phone.

Then stop. Don't start the next chunk until the owner says so.
