# Ready catalogue: popular products sellers add in seconds

Status: **approved by the owner 2026-12-07** with the defaults below; Open Food Facts dropped, Snap to add uses Gemini. **T1 and T6 built** (branch catalogue/t1-search, not merged). T6 left for T2: admin bulk photos named by barcode (needs the CSV drafts). Snap to add is off until `GEMINI_API_KEY` and `PHOTO_READ_ENABLED=true` are set on the server.
The four open questions use my suggested defaults (marked **default**). Change any of them before building.

## Why

Most grocery items are the same in every shop: a 52 g Lay's Classic, a 250 ml Frooti, a Dairy Milk 50 g. A new
shop should not type these in. It should find them ready, tick what it sells, set its price and stock, and be live
the same day. Each shop can still show its own photo and price.

## What exists today

| Part | Today |
|---|---|
| Shared catalogue | One product per real item (`products`, `product_variants`), checked by admin (QC), shared by every seller |
| Per-store offer | `listings`: store, price, MRP, stock, shelf, max per order |
| Add an existing product | Seller app: **scan the barcode** → `GET /seller/products/barcode/{code}` → `POST /seller/listings` |
| Seller search | `GET /seller/products?q=` searches **only the seller's own listings** |

Missing: finding catalogue products without a barcode, browsing by brand or category, ready content, bulk add, store
photos, and a way to report wrong catalogue details.

## The rule: facts are shared, the offer is the store's

| Shared by everyone (only admin changes them) | Each store's own |
|---|---|
| Name, brand, pack size and net quantity, barcode, category, veg mark, ingredients, manufacturer, FSSAI of the maker, HSN/GST | Price, MRP (packs carry different printed MRPs over time), stock, shelf, max per order, **its own photos**, a short store note ("Chilled", "Local favourite") |

"Lay's Classic 52 g" must mean the same thing in every store, for search, the veg mark and labelling law. A seller
whose item differs (another size, a local brand) creates a new product with the normal product form.

## Changes

### 1. Find catalogue products without a barcode

`GET /seller/catalogue?q=&brandId=&categoryId=&cursor=`: approved catalogue products, searched by name, brand
and barcode, each marked **"In your store"** when this store already lists it. Brands and categories come with
counts, so the app can show "Brands → Haldiram's (42)".

Seller app: a new **"Add from catalogue"** screen with search, brand chips and category chips. Tapping a product
opens the existing add sheet (price, MRP pre-filled from the catalogue's last known MRP, stock).

### 2. Starter collections and bulk add

Admin makes **starter collections** ("Top 100 snacks", "Daily dairy", "Cold drinks"). In the app, a seller opens a
collection, ticks items, and fills **one price sheet**: a row per item with price, MRP and stock. One "Add all" saves
them together. Rows left blank are skipped. Items already in the store are shown and skipped.

`POST /seller/listings/bulk` with up to 100 rows. Each row is checked exactly like a single add (price not above MRP,
product approved, not already listed), and the answer says which rows were added and why others were not.

### 3. Store photos and note

A store may add **up to 3 photos** and a **note (80 characters)** to its own listing. The customer app shows the
store's photos first and the catalogue photos after them. **Default: yes, allowed.**

- Stored per listing (new `listing_photos` table, same resizing as product photos).
- No admin check before they go live, so a shop is never held up. Admin can remove a store photo, and a customer
  can report one ("Photo doesn't match").

### 4. Suggest a correction

On any catalogue product: **"Something wrong?"** → pick what (name, size, photo, barcode, veg mark, other) and
write a line. Admin gets a queue (new `catalogue_reports` table), fixes the product once, and every store benefits.
The seller sees "Fixed" or "Not changed" with the admin's note.

### 5. Where the ready content comes from

| Source | Use | **Default** |
|---|---|---|
| **Your team in admin** | The top products, with photos you own or are allowed to use | **Yes: start with ~300 products** |
| **GS1 India DataKart** (official brand data by barcode, paid) | Later, once there are many stores | Later |
| Copying from other quick-commerce apps or brand websites | **Never.** Their photos and text are copyrighted, and scraping breaks their terms | — |

To speed up your team, I prepare **a starter list** (CSV): popular Indian products by category with **brand, name,
common pack sizes and category**, e.g. Parle-G, Maggi 2-Minute Masala, Frooti, Lay's, Kurkure, Dairy Milk, Amul
butter. It has **no barcodes and no MRPs**: barcodes must be scanned from real packs (making them up would put wrong
codes in the catalogue), and MRPs change. Admin imports the CSV as **drafts**; the team scans each pack's barcode,
adds a photo, checks the details and approves.

Admin gets **"Import catalogue (CSV)"**: one row per size, matched to an existing brand and product type, created as
drafts, with a report of rows it could not match.

### 6. Who creates catalogue products

**Default: as today.** Admin creates them, and a seller's new product joins the shared catalogue once admin approves
it. So the catalogue also grows from local shops' own items.

## Customer app

- The product page shows the store's photos first, then the catalogue's, and the store note under the price.
- Nothing else changes: customers already see per-store price and stock.

### 7. Snap to add: photos fill the product form (added 2026-12-07)

For a product that is not in the catalogue yet, the seller photographs the pack and AI fills the form.

**Flow in the seller app**

1. **Scan the barcode** (exists today). Found → list it as usual. Not found →
2. **Take up to 4 photos** with the camera, or pick them from the gallery: front of pack, back label, the side with
   net quantity / FSSAI / MRP. The app shrinks each to about 1,600 px before upload.
3. The backend sends the photos to the AI and gets back a fixed set of fields (below), each with **how sure** it is.
4. The create form opens **pre-filled**. Every AI field carries a small "From photo, please check" tag; fields the
   AI was unsure of are highlighted. The seller fixes anything wrong, sets price and stock, and submits.
5. Admin approves as for any product. The seller's photos become the catalogue photos (they took them), and the
   product joins the shared catalogue, so the next store only scans the barcode.

**Fields the AI reads**

| Field | Notes |
|---|---|
| Brand, product name | As printed |
| Net quantity + unit | e.g. 52 g, 750 ml |
| Printed MRP | Pre-fills MRP; the seller can change it |
| Veg / non-veg / egg mark | From the green / brown symbol |
| FSSAI licence number | 14 digits, from the label |
| Ingredients, allergens | Copied as printed |
| Manufacturer / packer name and address, country of origin | For the legal declaration |
| Shelf life / best before | e.g. "9 months from manufacture" |
| Barcode digits | Only if visible in a photo; the scanned barcode always wins |
| Suggested product type and category | Picked from WaahShop's own list of product types |

**Rules**

- **The seller always confirms.** AI never publishes anything; admin approval stays.
- **Read, don't guess:** a field the AI cannot read stays empty, never invented. Small print it is unsure of is marked unsure.
- **Photos only of the pack.** The app says so; photos are used only to fill this product.
- **Admin bulk version:** admin uploads a folder of photos named by barcode (e.g. `8901058000290-1.jpg`); photos
  attach to the matching CSV rows, and the same reading fills empty fields of those drafts.

**How it is built**

- Backend: `POST /seller/products/read-photos` (multipart, up to 4 images) → returns the fields above with a
  confidence per field. The AI call runs on the server, so the API key never reaches the phone.
- **Gemini first (the owner has a Gemini key, 2026-12-07).** A small `PackReader` interface; the first driver is:
  - **Gemini** (Google): model set in `.env` (default `gemini-3.8-flash`), through Google's official Gemini API, JSON
    output with a response schema. Key: `GEMINI_API_KEY`. **Paid tier only**: on Google's free tier, Google may use the
    data to improve its products.
  - **Claude** (Anthropic) is a second driver added later **only if the owner gets an Anthropic key**: `claude-opus-5-5`
    through the official Anthropic PHP SDK, same fields and JSON shape. Not built now.
- Settings in `.env`: `PHOTO_READ_PROVIDER=gemini`, `PHOTO_READ_MODEL` (optional), `GEMINI_API_KEY`,
  `PHOTO_READ_ENABLED`, and a daily limit per seller and for the whole site. Switching provider is one line, no code.
- Off switch: with `PHOTO_READ_ENABLED=false` (or no key) the app hides "Snap to add" and the normal form works as today.
- Every read is logged (seller, product, provider, model, tokens, cost) so admin shows the monthly spend per provider.
- **Admin test page:** run test photos through the reader and see every field it filled, to check accuracy on your own
  packs before switching it on (and to compare models, e.g. Flash vs Flash-Lite).

**Cost:** each read sends up to 4 photos plus instructions and gets back one short JSON answer. Rough figures per
product (USD per 1M tokens, December 2026): Claude Opus 5.5 $4 in / $20 out ≈ ₹6; Gemini 3.8 Flash $0.75 in / $3.75
out ≈ ₹1 (Google's promotional price until 31 Dec 2026, then $1.50 / $7.50 ≈ ₹2). I will measure the real figure on
test packs before switching it on, and report accuracy and cost.

## Build order (each one a chunk: built, tested, then stop)

| # | Chunk | Contents |
|---|---|---|
| T1 | Catalogue search | `GET /seller/catalogue` with brand and category counts; "Add from catalogue" screen in the seller app |
| T2 | Starter content | Admin CSV import (drafts) and the starter list CSV |
| T3 | Collections and bulk add | Admin starter collections; bulk price sheet in the seller app; `POST /seller/listings/bulk` |
| T4 | Store photos and note | `listing_photos`, note on listings, seller app upload, customer API and app show them, admin removal |
| T5 | Corrections | `catalogue_reports`, "Something wrong?" in the seller app, admin queue, seller sees the outcome |
| T6 | Snap to add | Photos in the seller app's create screen; `POST /seller/products/read-photos`; AI-filled form with "please check" tags; usage log and limits; admin bulk photos by barcode |

Every chunk keeps `composer ci:check` and the app typechecks green, and adds tests for what it adds (e.g. bulk add
skips items already listed and reports a price above MRP; a store photo shows only on that store's listing; the
catalogue search marks "In your store").

## Questions for the owner (defaults used above)

| # | Question | Default |
|---|---|---|
| 1 | Content source | Your team for the top ~300 (no outside product databases), DataKart later if wanted |
| 2 | Store photos | Allowed, up to 3, live at once, admin can remove |
| 3 | Who adds catalogue products | Admin, plus sellers' products once admin approves (as today) |
| 4 | Bulk add in the first version | Yes (T3) |
| 5 | Snap to add (T6): AI service | **Gemini** (owner has the key), paid tier, `gemini-3.8-flash` by default; the key goes only in the server's `.env`. Claude can be added later if wanted |
| 6 | Daily limits for Snap to add | 50 reads per seller per day, 1,000 for the whole site (change in `.env`) |
| 7 | When to build T6 | Right after T1, so new stores can both search the catalogue and snap what is missing |
