# Seller product form: every product type, phone first (chunk 3)

Status: **approved by the owner 2026-11-28** with the four suggestions below accepted. **P1–P4 implemented** (P3 Safari camera fallback remains pending). P3 camera scanning and barcode lookup are implemented for browsers with the BarcodeDetector API. Entering the barcode works as a fallback. iPhone Safari camera scanning still needs the ZXing dependency, which could not be installed while npm registry access was unavailable. Windows can be used for implementation; final camera validation requires an iPhone or Mac.
Code: `backend/resources/views/pages/seller/⚡products-create.blade.php` (the wizard) and the product
type ("vertical") models in `backend/app/Models`.

## Why

Sprynt sells anything: groceries, toys, decor, gifts. A seller (OriginItems first, more sellers later) must be able
to add a product from their phone in a couple of minutes. The form must ask only what that product type needs:
a pack of atta needs FSSAI and shelf life, a toy needs an age group and a BIS licence, a lamp needs neither.

## What exists today (from Khilauna)

| Part | Today |
|---|---|
| Steps | 6: product type → brand → photos → details → variants → review. Works on phones (sticky Next bar, camera photos, autosave draft) |
| "Already in the catalogue?" | Text search first; a match is sold with a 4-field "quick sell" (SKU, MRP, price, stock) |
| Product types | `verticals`, each with its own attributes (`vertical_attributes`: text, number, select, multi-select, yes/no; some are "variant" attributes such as Size or Colour). Each type carries HSN, GST, return window, BIS required, heavy |
| Sizes | Variant attributes make a grid of rows: SKU, MRP, price, stock, barcode, weight |
| Net quantity | **One per product** (`products.net_quantity` + unit) |
| Legal details | Per seller per product (`seller_product_declarations`): country of origin, manufacturer, packer, importer, consumer care, BIS licence |
| Extras | "Write with AI", "Not sure? Let AI suggest the type", product video, personalisation (kept) |

Most of this fits. The gaps for "anything, from a phone" are below.

## Changes

### 1. Start with a scan

The first screen becomes **Scan barcode** (big button) with "or search by name" under it.

- Scanning reads the barcode with the phone camera in the browser. Android Chrome has a built-in barcode reader;
  iPhone Safari does not, so a small scanning library (ZXing) is used there. Typing the number works everywhere.
- **Barcode found** in the catalogue → the existing quick sell opens for that size: MRP, price, max per order. Done.
- **Not found** → a new product starts with that barcode already filled in on its first size.
- Search by name works as today.

### 2. Five steps instead of six

| Step | What the seller does |
|---|---|
| 1. Type | Pick the product type (search, or "Let AI suggest" from a photo, as today) |
| 2. Photos | Camera or gallery, pick the main photo (as today) |
| 3. Details | Name, **brand (moved here)**, description, highlights, then **the type's own fields**, grouped (below). "Write with AI" stays |
| 4. Sizes and price | One row per size: size label, net quantity + unit, MRP, price, barcode, stock, **max per order**, weight |
| 5. Review | One screen with everything, legal details (declaration) and Submit. Admin approves before it goes live (as today) |

Brand was its own step only to pick one name; a picker inside Details saves a whole screen on a phone.

### 3. The type's own fields, in groups

Product types keep deciding their fields (`vertical_attributes`). Two small additions make them work for any type:

- **`group`** on each attribute: e.g. *About the product*, *Food information*, *Safety*, *Size and care*. The form
  shows one heading per group, so a food product shows a "Food information" block and a toy does not.
- **`help`** on each attribute: one line under the field, e.g. "As printed on the pack".

Starter product types (seeded, editable by admin, more can be added without code):

| Type family | Fields from the type (examples) |
|---|---|
| Fruits and vegetables | Grade, origin state |
| Packaged food, dairy, snacks, drinks, staples | **Shelf life**, **ingredients**, allergens, storage instructions, nutrition (optional) |
| Household and cleaning | Usage, safety warnings |
| Toys (Khilauna's, kept) | Age group, material, safety warnings; BIS licence required where the type says so |
| Decor, lamps, gifts | Material, dimensions, care instructions |

### 4. Food needs three things the form can't ask today

| Need | Where it goes | Why there |
|---|---|---|
| **Veg / non-veg / egg / none** | New product column `food_mark` | The app shows the mark on every product card (`ProductCard.isVeg`), so it must be a real column, not a text field |
| **FSSAI licence number** | New declaration column `fssai_licence`, asked when the type says **"FSSAI required"** (new tick on the product type, like "BIS required") | Licences belong to the seller (or their manufacturer), like the BIS licence; required on the label by law for food |
| **Net quantity per size** | New variant columns `net_quantity` + `net_quantity_unit` | 500 g and 1 kg of the same atta are one product with two sizes. Today net quantity is one per product. The product-level value stays as the default for one-size products |

**Expiry dates are not in this form.** They belong to each batch of stock and are recorded when stock arrives at
the dark store (the store app's "stock in" screen). The form only asks for shelf life.

### 5. Max per order

New listing column `max_per_order` (blank = the store default, 8). The app already expects it (`Variant.maxQty`);
it stops one customer emptying the shelf of a deal.

### 6. Phone details

- One column, fields at least 48 px tall, number pad for prices and quantities, the camera for barcode and photos.
- "Step 3 of 5" with the Next button always visible above the keyboard (as today).
- Autosave on every step (as today), so a seller can stop mid-way and continue later from "Drafts".
- Units list: g, kg, ml, l, piece, pack, pair, cm, m (adds *piece* and *pack* to today's list).

## Admin side

- Product type editor: the new **FSSAI required** tick, and **group** and **help** on each field.
- Product review (QC) shows the food mark, FSSAI number and per-size net quantity.

## What it means for the customer app

The API serves these new fields, which the contract already has slots for:
`food_mark` → `isVeg` on cards, sizes' net quantity → `Variant.label`/`netQuantity`, `max_per_order` → `maxQty`,
the type's grouped fields + declaration → `ProductDetail.details` rows ("Shelf life", "FSSAI licence", "Ingredients"…).

## Build order (each one a chunk: built, tested, then stop)

| # | Chunk | Contents |
|---|---|---|
| P1 | Data | Migrations: `food_mark`, variant net quantity, `max_per_order`, `fssai_licence`, type "FSSAI required", attribute `group`/`help`. Seed the starter grocery, household and decor types |
| P2 | Form | Five steps, brand in Details, grouped type fields, food mark, sizes grid with net quantity and max per order, FSSAI in declarations |
| P3 | Scan | Barcode scan start screen, found → quick sell, not found → new product with the barcode |
| P4 | Admin | Done: FSSAI type control, attribute group/help editor, and QC display for food mark, seller FSSAI licence, and per-size net quantity |

P3 camera scanning uses the browser BarcodeDetector API where supported; typed barcode lookup remains available, while Safari ZXing fallback is pending npm registry access; a Windows retry again failed with `ENOTFOUND registry.npmjs.org`. Windows can build the integration; validating camera behavior requires iPhone or Mac.

Every chunk keeps `composer ci:check` green and adds Pest tests for what it adds (e.g. a food type refuses
submission without FSSAI; a toy type never asks for it; a scanned barcode that exists opens quick sell).

## Questions for the owner

| # | Question | My suggestion |
|---|---|---|
| 1 | Nutrition table: required for packaged food? | Optional field for now (the pack photo usually shows it) |
| 2 | Default max per order | 8 per size, admin can change it |
| 3 | Can sellers create new product types? | No: they pick from the list, or "Ask for a new type" (admin adds it), as with brands today |
| 4 | Loose items (vegetables by weight, e.g. "approx. 1 kg") | Sold as fixed packs for now ("1 kg"); weighing at packing comes later if needed |
