# Handover: generic name, barcode states, "Fix details" (A, B, C)

Written 2026-12-07 for the next agent. Owner approved the plan in principle; confirm with the owner before starting
each part, build one part at a time (A, then B, then C), test, then stop and report. Plain, short answers.

## Project in one paragraph

WaahShop (formerly "Sprynt") quick-commerce monorepo at `D:\xampp\htdocs\sprynt`: Expo apps `apps/customer`,
`apps/seller`, `apps/rider`; packages `packages/{types,api,brand,ui}`; Laravel 13 backend in `backend/` (Livewire
admin, Pest, PHPStan level 7 at 0 errors). `main` is live on app.waahshop.com (Lightsail; the owner runs
`sudo bash deploy/update.sh` on the server, you have no server access). Read `sprynt-memory.md` and
`docs/prompts/catalogue-templates.md` (ready catalogue spec, T1 search and T6 Snap to add are built) first.

## Rules

- `D:\xampp\htdocs\khilauna.com` is a separate project: never touch it.
- Commit or push only when the owner says so. Branch: `catalogue/t1-search`.
- Current state: commit `89411d3` (keypad + barcode camera) is not pushed. Uncommitted and working (owner tested on
  phone): `apps/seller/src/components/SnapToAdd.tsx` upload fix (Expo's global fetch cannot send `{uri,name,type}`
  form parts; it now sends `{name, type, bytes: () => new File(uri).bytes()}` from `expo-file-system`), plus
  `expo-file-system` in `apps/seller/package.json` and `package-lock.json`. Leave `claude-restart.bat` alone.
- Backend checks: delete `backend/bootstrap/cache/config.php`, then `composer ci:check` in `backend/` (Pint, PHPStan,
  Pest; 973 tests green now). App checks: `npx tsc --noEmit` in `apps/seller`; `npx vitest run` in `packages/api`.
- Every new API endpoint: add it to `packages/types/src/endpoints.ts`, `packages/api/src/meta.ts`, a mock in
  `packages/api/src/mock/handlers.ts`, and bump the count in `packages/api/test/mock-flow.test.ts` (79 now).
- Do not run Prettier on existing seller app files (they are not Prettier-formatted; it rewrites whole files). Keep
  their style: single quotes, long lines, CRLF where the file has CRLF.
- In Git Bash, `sed`/inline `node -e` mangle backslashes in PHP namespaces: use the Edit tool or a script file.
- Money in paise. API keys never in chat or in the app; Gemini key only in the server `.env`.
- Local testing: backend `php artisan serve --port=8000`; seller web `EXPO_PUBLIC_API_URL=http://localhost:8000 npx
  expo start --web --port 8084` (the owner's own Expo on 8083 points at live, do not restart it). Local test seller:
  phone 9000000001, OTP 123456. For Snap to add locally without a key, run a fake Gemini (see
  `backend/app/Catalog/PhotoRead/GeminiPackReader.php`; set `GEMINI_BASE_URL` to the fake, `GEMINI_API_KEY=local-fake`,
  `PHOTO_READ_ENABLED=true` as shell env vars of `php artisan serve`).

## A. Generic name (small; unblocks admin approval today)

Problem: admin product QC (`resources/views/pages/admin/catalog/⚡products.blade.php` ~line 652, rule in
`Product::missingDeclarations()`) blocks approval when `products.generic_name` is empty. The website wizard
(`resources/views/pages/seller/⚡products-create.blade.php` ~line 541) defaults it to the product type (vertical)
name; the seller app API (`SellerCatalogService::createProduct`, `SellerCreateProductRequest`) never sets it, so every
app-created product is blocked.

Build:
1. `SellerCreateProductRequest`: optional `genericName` (string, 2–120). `createProduct`: save
   `generic_name = genericName ?: vertical name`. Add `genericName?` to `CreateSellerProductRequest` in
   `packages/types/src/seller.ts`.
2. Seller app `apps/seller/src/app/create.tsx`: a "Generic name" field (e.g. "Biscuits"), pre-filled from the chosen
   product type, editable, with the photo tag like the other fields.
3. Snap to add: add `genericName` to `PackFields::FIELDS` ("Common or generic name of the commodity as printed, e.g.
   'Biscuits'"), to `SellerPackFields` in types, and prefill it in `applyRead`.
4. Backfill once: a migration that sets `generic_name` = vertical name for products with empty `generic_name` that were
   created through the app (`created_by` set, `qc_status` qc_pending). Tell the owner it runs on the next deploy.
5. Tests: create via API without genericName gets the vertical name; with it keeps it; AI field cleaned; admin
   approval no longer blocked for such a product.

## B. Barcode states (stop paying for an AI read that can't be used)

Problem: `SellerCatalogService::barcode()` returns `catalogProduct` only for approved products, so a barcode that
belongs to a product waiting for QC or rejected looks "not found"; the seller pays for a Snap to add read and only at
Publish gets "This barcode is already in the catalogue" (createProduct blocks any existing barcode).

Rules (owner's table):

| Barcode state | Seller who submitted it | Another seller |
|---|---|---|
| Not in catalogue | Snap to add or normal form | same |
| Approved | listed: edit price/stock; not listed: list it | list it |
| Waiting for approval | "Waiting for approval", price/stock editable | "Being checked by our team": may add price and stock now; the listing goes live by itself on approval (no second product) |
| Waiting, details missing | "Fix details" (part C) | as above; only submitter or admin change shared facts |
| Rejected | show reason, "Fix and resubmit" (part C) | treat as new: may submit; the rejected entry stops holding the barcode |

Build:
1. Barcode lookup returns a `state` (`none`, `approved`, `pending`, `rejected`), `mine` (submitted by this merchant),
   the product summary for pending too, and for the submitter the missing details and rejection reason. Keep other
   merchants' pending details minimal (title, image, pack size only). Update types/mocks.
2. Adding a listing to a pending variant (`addListing`): allow it; the listing must not sell until the variant is
   approved (check how customer queries filter by QC; add a test that it is hidden from customers until approval and
   visible after).
3. Rejected barcodes: allow a new submission (e.g. clear the barcode on the rejected variant, or skip rejected
   variants in the duplicate check, whichever keeps data sane; explain the choice).
4. Snap to add: start with "Scan the barcode first" (`apps/seller/src/components/BarcodeScanButton.tsx`); if the
   barcode is in the catalogue in any state, show the matching state instead of photos. `POST
   /seller/products/read-photos` accepts optional `barcode`; if it exists in the catalogue, return 409 with the match
   and make no AI call (no cost, still not logged as a read). After a read, if the AI-read barcode exists, show the
   match instead of the form.
5. Seller app `scan.tsx` and `create.tsx` show each state per the table.
6. Tests for every row of the table and the no-AI-call 409.

## C. "Fix details" in the seller app

For the seller's own products waiting for QC or rejected: edit name, brand, generic name, pack size, veg mark, add or
remove photos (and Snap to add photos), then resubmit (rejected → qc_pending). After approval, edits go through
`pending_changes` like the website (`Product::PENDING_CHANGE_FIELDS`, `resources/views/pages/seller/⚡products-edit.blade.php`
shows how). New endpoints e.g. `GET /seller/products/{id}` and `PATCH /seller/products/{id}`; only the creating merchant
may edit shared facts. Entry points: products list badge "Needs details" / "Rejected", and the scan result from B.
Tests: only the creator can edit, edits on approved products become pending changes, resubmit moves rejected to
qc_pending, admin sees the fixed fields.

## Report back to the owner after each part

What changed, tests run and passing counts, what was checked in the browser, what still needs the phone, and that
nothing is committed until they say so.
