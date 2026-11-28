# Sprynt: audit of the Khilauna Laravel project (step 1)

> **Reference only (2026-11-28).** The owner decided Khilauna is totally separate and will not be changed.
> Sprynt is built only in `D:\xampp\htdocs\sprynt`. Use this page for ideas about how things can be built
> (modules, money in paise, OTP, Razorpay, fees, settlements), not as a change list. D1 and D2 below no longer apply.

Date: 2026-11-28. Read-only audit: nothing in the Laravel project was changed, run or tested.
Project: `D:\xampp\htdocs\khilauna.com\shop`, branch `master` at `73e684c` (clean except an untracked `storefront/` build folder).

## What the project is today

A multi-seller **kids' toys / decor / gifts marketplace**, not launched yet (staging on Hostinger shared hosting).
Laravel 13, Livewire 4 single-file pages, Flux UI, Fortify, spatie/permission, Pest, PHPStan level 7.
About 45 modules under `app/`, 140 migrations, three web areas: storefront, `/seller`, `/admin`.

## Three decisions needed before anything else

| # | Question | Why it matters |
|---|---|---|
| **D1** ✅ **Decided 2026-11-28: keep both.** Khilauna keeps running; Sprynt is added alongside, nothing is removed | Does the **Khilauna toy site keep running** in the same Laravel app next to Sprynt? | If yes, almost nothing can be removed (courier shipping, returns, makers and personalisation all stay for Khilauna). Sprynt is then added as a second mode, not a replacement. If no, the Remove list below applies |
| **D2** | **Merge the `headless` branch first?** | It is unmerged, 56 commits behind master, and already has multi-site support (`app/Sites`: a brand per domain with its own look, orders and catalogue) plus a read-only **`/api/v1`** (site, categories, products, search, home, pages). It would give Sprynt a "site" and an API start. Merging means resolving 56 commits of drift |
| **D3** | **Hosting** | Staging is shared hosting with no queues worker, Redis or WebSockets. Live tracking and dispatch need a VPS/Lightsail (`docs/lightsail.md` exists) |

## Keep (works for Sprynt as it is, or nearly)

| Area | Where | Notes |
|---|---|---|
| Admin backoffice, staff, roles, activity log | `routes/admin.php`, `pages/admin`, spatie/permission | Becomes the Sprynt backoffice |
| Phone OTP login | `app/PhoneAuth` (MSG91 + 2Factor drivers) | Off by default, no SMS provider picked yet |
| Catalogue | `Product`, `ProductVariant`, `Listing`, `Category`, `Brand`, `Vertical` | Already has `barcode`, `net_quantity` + unit (g/kg/ml/l/count), `weight` |
| Cart, checkout, orders, invoices, credit notes | `app/Checkout`, `app/Orders`, `CartService` | Money in paise, ULID order ids |
| Payments: Razorpay + COD, refunds, reconciliation | `app/Payments` | |
| Coupons (with who pays) | `app/Coupons` | |
| Sellers, commission/fees, settlements, payouts | `app/Sellers`, `app/Fees`, `app/Settlements`, `app/Pricing` | Already seller-aware; OriginItems is a seller |
| Reviews, helpdesk/support | `app/Reviews`, `app/Helpdesk` | |
| Branding, content/home sections, SEO | `app/Branding`, `app/Content`, `app/SEO` | Home sections can feed app banners/rails |
| Search (database engine) | `app/Search` | Meilisearch (S2) paused |
| Exports, GST reports, alerts | `app/Exports`, `app/Orders/Exports`, `app/Alerts` | |

## Change (exists but must work differently for 10-minute delivery)

| Area | Today | Sprynt needs |
|---|---|---|
| **Order statuses** | `OrderStatus`: pending_payment, placed, cancelled, completed, refunded. `SellerOrderStatus`: placed → confirmed → packed → shipped → delivered (+ rto, lost) | placed → accepted → picking → packed → rider_assigned → picked_up → arriving → delivered. Best done as new states on `SellerOrder` (one package per store), keeping the existing ones for Khilauna if D1 = yes |
| **Stock** | One `listings.stock` number per seller listing | Stock **per dark store** (new `store_stock` table), reserved at checkout |
| **Addresses** | `customer_addresses` has **no latitude/longitude** | Add lat/lng + map pin; checkout checks the address is inside a store's polygon |
| **Delivery charges** | `app/Delivery`: per-package, by weight, courier-style (spec `delivery-charges.md`, D1/D2 built, switched off) | Flat delivery fee + small-cart fee + handling fee + surge + tip, per store |
| **Seller flow** | Seller ships from own pickup address via courier | Model A: seller stock sits in our dark store. Model B: a shop is a store and our rider picks up. Plus the "allow other sellers" switch |
| **Returns** | Courier-based returns, RTO, courier claims (`app/Returns`) | Quick-commerce style: refund/replace on missing or damaged items at delivery, no courier pickup |
| **Fees** | Fee schedules include courier shipping slabs | Drop shipping slabs for Sprynt orders; add rider cost if needed |
| **Exception handler** | Already renders JSON for `api/*` | Fine; just needs the API routes |

## Add (new for Sprynt)

| Area | What |
|---|---|
| **Mobile API** | `routes/api.php`, `/api/v1` with **Sanctum** (not installed yet), groups `customer/*`, `rider/*`, `store/*`, API Resources, Pest tests. The `headless` branch has a read-only start (D2) |
| **Dark stores** | stores, delivery polygons, opening hours, serviceability + ETA check |
| **Store stock** | stock per store, reservations, GRN (stock in), low-stock and expiry alerts, shelf location for pick lists |
| **Fulfilment** | picking, packing, out-of-stock handling, hand-off to rider |
| **Riders** | accounts + KYC, `pay_type` (commission/salary), shifts/attendance, pay rules, earnings, COD cash ledger, payouts, SOS |
| **Dispatch + tracking** | assign rider (manual first, auto later), live location via **Reverb + Redis** (`BROADCAST_CONNECTION=log` today) |
| **Push** | device tokens per user/rider/picker, Expo push sending |
| **Admin screens** | stores, polygons map, store stock, riders, dispatch board, fee settings, "allow sellers" switch |

## Not used by Sprynt (D1 = keep both, so nothing here is deleted)

Sprynt orders must skip these; Khilauna keeps using them.

| Module | What it is | Why it might go |
|---|---|---|
| `app/Shipping` (Shiprocket, Ekart, labels, tracking webhooks, admin shipments/rates) | Courier shipping, 63 files | Riders replace couriers |
| Courier parts of `app/Returns` (RTO, claims) | | No couriers |
| `app/Makers` | Artisan/maker programme with its own app pages | Toy-site specific |
| `app/Personalisation` + `PersonalisationRules` | Made-to-order fields (name on a lamp) | Not used in quick commerce |
| Product declarations / BIS toy rules | Toy compliance | Toy-specific; grocery needs FSSAI instead |
| Google Shopping feed, Blog, Marketing (Brevo), Enquiries, Wishlist share, AI product help, Visitor insights | Web-store marketing | Keep or drop per owner; none blocks Sprynt |
| `storefront/` (Next.js, untracked build output) and the `headless` Next.js parts | Parked by owner on 2026-11-17 | Not needed for Expo apps |

If D1 = "Khilauna keeps running", this list becomes **"not used by Sprynt"** and nothing is deleted.

## Risks and notes

- The handoff rules apply: delete `bootstrap/cache/config.php` before tests, keep PHPStan at 0, `composer ci:check` green, never run demo seeders on the local (real) catalogue.
- The `docs/HANDOFF.md` note is from 2026-11-05 (`61f07cf`); master has moved on a lot since (delivery charges, makers app, seller phone pages, support sign-in).
- Index names are limited to 64 characters on MariaDB; polygon/geo queries need checking on MariaDB/MySQL, not only SQLite.
- Not checked: running the test suite, the `headless` merge effort in detail, staging data.
