# Ready catalogue: popular products sellers add in seconds

Status: **draft, 2026-12-06, waiting for the owner's OK.** Nothing is built yet.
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
| **Open Food Facts** (free open database, barcode lookup) | Pre-fill name, brand, size, ingredients, veg mark when an admin or seller enters an unknown barcode. Photos are CC BY-SA, so show "Photo: Open Food Facts" and keep the licence link | **Yes, as pre-fill only**: an admin always checks before it goes live |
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

## Build order (each one a chunk: built, tested, then stop)

| # | Chunk | Contents |
|---|---|---|
| T1 | Catalogue search | `GET /seller/catalogue` with brand and category counts; "Add from catalogue" screen in the seller app |
| T2 | Starter content | Admin CSV import (drafts), the starter list CSV, Open Food Facts barcode pre-fill with attribution |
| T3 | Collections and bulk add | Admin starter collections; bulk price sheet in the seller app; `POST /seller/listings/bulk` |
| T4 | Store photos and note | `listing_photos`, note on listings, seller app upload, customer API and app show them, admin removal |
| T5 | Corrections | `catalogue_reports`, "Something wrong?" in the seller app, admin queue, seller sees the outcome |

Every chunk keeps `composer ci:check` and the app typechecks green, and adds tests for what it adds (e.g. bulk add
skips items already listed and reports a price above MRP; a store photo shows only on that store's listing; the
catalogue search marks "In your store").

## Questions for the owner (defaults used above)

| # | Question | Default |
|---|---|---|
| 1 | Content source | Your team for the top ~300, Open Food Facts as barcode pre-fill (admin checks), DataKart later |
| 2 | Store photos | Allowed, up to 3, live at once, admin can remove |
| 3 | Who adds catalogue products | Admin, plus sellers' products once admin approves (as today) |
| 4 | Bulk add in the first version | Yes (T3) |
