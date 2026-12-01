# Sprynt: cleanup + SaaS prompts (for a coding agent)

How to use: give the agent the **Shared rules** block plus **one chunk** at a time. When it says the chunk is done,
bring it back to Claude to verify. Do not start the next chunk until the last one is verified.

Written 2026-11-30 from an analysis of the repo at commit `fe2ee9c` (branch `dev`).

---

## Decisions (owner: change these before handing off)

These were open questions. The prompts below use the **default** shown. Edit this table if you want something else.

| # | Question | Default used |
|---|---|---|
| D1 | SaaS model | **Marketplace first** (one Sprynt customer app; customers see local shops near them). White-label (own branded app per shop) is a later paid plan. Design tables so white-label is possible later (branding per merchant) |
| D2 | Customer website | **Apps only.** The web keeps: super-admin, merchant panel, a simple public landing page, legal pages (terms, privacy, grievance officer). No web cart/checkout |
| D3 | Old web order system + database | **Delete it and start a fresh database.** Nothing is live; local test data may be lost |
| D4 | Toy declarations/BIS, personalisation | **Remove** both. FSSAI fields stay |

---

## Shared rules (paste at the top of every chunk)

```
You are working on Sprynt, a quick-commerce platform (10-minute delivery) in D:\xampp\htdocs\sprynt.
- backend/      Laravel 13 (Livewire 4, Flux, Pest, PHPStan), SQLite locally
- apps/customer, apps/seller, apps/rider   Expo (React Native) apps
- packages/api, packages/types, packages/ui, packages/brand   shared TS packages
Read sprynt-memory.md and docs/prompts/cleanup-and-saas.md (the Decisions table) first.

Hard rules:
1. NEVER read-write anything outside D:\xampp\htdocs\sprynt. D:\xampp\htdocs\khilauna.com is a separate project:
   you may READ it for ideas, never change any file, branch or database there.
2. Work on a new git branch named in the chunk. Do NOT commit to dev or main, do NOT push, do NOT merge.
   Make small commits on your branch with clear messages.
3. Do only this chunk. If something is unclear or a decision is missing, stop and write the question in your report;
   do not guess on product decisions.
4. Money is always integer paise. Order ids are ULIDs. Store UTC, show Asia/Kolkata.
5. Controllers stay thin: logic goes in service classes under app/<Module>/Services. Validation in FormRequests.
6. When you delete a feature, delete ALL of it: routes, controllers, Livewire pages/components, Blade views,
   models, enums, events/listeners, jobs, commands and schedules (routes/console.php), service providers
   (bootstrap/providers.php), config files, .env.example keys, translations, JS/CSS, seeders, factories, tests, docs.
   Afterwards grep the whole backend (excluding vendor/ and node_modules/) for the module name and fix every leftover.
7. Before you report done, run in backend/ and paste the real output summary:
     composer install (only if composer.json changed)
     php artisan migrate:fresh --seed
     vendor/bin/pint --test
     vendor/bin/phpstan analyse --memory-limit=512M        (must be 0 errors)
     php artisan test                                       (must be all green)
     php artisan route:list --except-vendor > nothing must error
   And in the repo root: npm run typecheck ; npm test -w @sprynt/api
   If a command fails and you cannot fix it, say so plainly. Never claim something passed that you did not run.
   Known baseline on dev (fe2ee9c), NOT caused by you, fixed in Chunk 4: PHPStan 90 errors only in
   app/Http/Controllers/Api/V1/Customer/*, app/Delivery/*, database/seeders/GroceryProductSeeder.php; Pint fails on
   CatalogController, OrderController, CustomerOrder; 5 failing tests (DashboardOrdersNavigationTest,
   AdminOrderInsightTest, 2x MultiSellerVisibilityTest, ReturnScreensTest). Your chunk must add NO new errors or failures.
   If PHP cannot read files in your sandbox, say so and Claude will run the checks.
8. Report at the end with: branch name, list of commits, what was removed/added (table), commands run with
   results, anything left undone, open questions.
```

---

## Chunk 1 — Remove modules quick commerce does not use

Branch: `cleanup/1-remove-unused-modules`

```
Goal: delete Khilauna toy-shop / web-marketing features that Sprynt does not use. Follow Shared rule 6 for each.

Delete completely:
| Module / feature | Where to look |
|---|---|
| Personalisation (made-to-order fields, photos, LED lamps page) | app/Personalisation, PersonalisationRules, storefront personalised-lamps, admin content personalised-page, personalisation photo route |
| Product videos / reels / video engagement | product_videos, video engagement tables, admin catalog video-engagement, /watch/{reel} route |
| AI product help | app/Ai, ai_requests |
| Visitor insights + cookie banner | app/Insights, admin insights pages, cookie-choices route |
| Email marketing (Brevo, newsletter) | app/Marketing, admin marketing/email, newsletter + brevo webhook routes |
| Bulk / corporate enquiries | app/Enquiries, storefront bulk-orders, admin enquiries pages |
| Wishlist | app/Wishlist, storefront wishlist |
| SEO module, sitemaps, llms.txt, SEO redirects | app/SEO, SitemapController, LlmsTxtController, admin seo pages. Keep a plain robots.txt |
| Catalog import | app/CatalogImport |
| Google login / One Tap | GoogleLoginController + routes (phone OTP stays the only customer login) |
| Storefront "sell" page, seller public page, category landing pages | storefront sell, seller-show, CategoryLandings, RedirectToCategoryLanding |

Kept on purpose (decided 2026-11-30 during Chunk 1):
- Product declarations (country of origin, manufacturer, packer, importer, consumer care, net quantity, generic name)
  are Legal Metrology rules for every product sold online in India, groceries included. The BIS licence switch stays
  too (off by default; toys need it). Only personalisation was removed.
- Courier Shipping and courier Returns moved to Chunk 2: they are wired into the old web order flow that Chunk 2
  deletes, so they go together with it.

Code that other kept modules call (e.g. app/Pricing, app/Alerts, app/Services/AdminOrderActions reference Shipping):
remove the call and any now-dead branch; if a kept feature truly needs it, stop and ask.

Database: do NOT write "drop table" migrations. Delete the migration files that only create/alter these tables,
and remove the columns these features added from the remaining migrations (e.g. shipping fields on seller_orders,
declaration columns). Fresh DB is allowed (Decision D3). `php artisan migrate:fresh --seed` must work.

Do NOT rework in this chunk: app/Orders, app/Checkout, storefront cart/checkout/orders pages, Payments, Coupons,
Fees, Settlements, Helpdesk, Delivery (chunk 2 handles those). You MAY make the smallest edits inside them that are
needed to drop calls, bindings, columns or UI for the modules removed above (e.g. a PersonalisationService call in
order placement, a Returns binding in OrdersServiceProvider). Their own flows must keep working and their tests stay green.
If a kept feature needs a small helper from a removed module (e.g. SettlementPriceCalculator uses Shipping's
chargeable-weight calculation), move just that helper into the kept module (e.g. app/Pricing) with the same behaviour
and its tests, and list it in the report. Do not change any money result (prices, fees, payouts) in this chunk.
Only stop to ask if keeping the behaviour is impossible.
```

**Claude verifies:** grep for every removed name, migrate:fresh, PHPStan, tests, routes, nothing kept was broken.

---

## Chunk 2 — One order system (keep the app one)

Branch: `cleanup/2-single-order-system`

```
Problem: there are two order systems.
- OLD (website, Khilauna): tables carts, cart_items, checkout_intents, orders, seller_orders, order_items,
  order_status_histories, deleted_orders, order_item_fee_snapshots, credit notes, + app/Orders, app/Checkout,
  app/Services/CartService, storefront cart/checkout/order pages, admin orders-index/orders-show.
- NEW (used by the 3 apps through /api/v1): customer_carts, customer_cart_items, customer_orders,
  customer_order_items, customer_order_transactions, customer_order_deliveries, riders.

Goal: keep only the NEW system. Move the useful parts of the old modules onto customer_orders, then delete the old.
Progress (2026-12-01): Chunk 2 is done in three parts, each its own commit.
- 2a DONE: removed the customer web shop (product list/page, cart, checkout, orders, addresses, customer support
  pages), app/Checkout, the web CartService and carts, courier Shipping and Returns, the old admin and seller order
  screens (admin "app orders" and the seller app replace them), courier delivery-charge and shipping-rate admin pages.
  The old Orders module, Payments, Settlements, Fees, Coupons, Alerts and Exports stay until 2b/2c re-point them.
  Courier/returns tables stay in the migrations until 2c (some of those migrations also alter old order tables).
- 2b DONE: real Razorpay on app orders (server-side order, signature check, webhook, retry), real refunds on
  cancel, coupons in the app cart (apply/remove/list, redeemed with the order, released on cancel), unpaid online
  orders expire with stock and coupon back, goods-only seller settlements on delivery (fees from Admin -> Fees, held
  settlements.app_hold_days, then the usual weekly payouts).
  GST invoices at delivery: one per seller for the goods (the seller is the supplier) and one from the platform
  (OriginItems' registration, config/invoices.php) for the delivery, small-cart and handling fees; CGST+SGST or IGST
  by state; numbers SP/SF{year}-00001 per supplier; GET /orders/{id}/invoices with signed print links.
  The CA should still confirm the fee SAC codes (996812 delivery, 998599 small-cart/handling) and the 18% rate.
- 2c TODO: delete the old order tables and modules, admin app-orders actions (cancel, refund, assign rider), API tests.
Also delete in this chunk (moved from Chunk 1): courier shipping (app/Shipping, Shiprocket, Ekart, shipments,
labels, rates, tracking webhooks, config/shipping.php, admin shipments/shipping-settings/shipping-rate/seller-pickup)
and courier returns (app/Returns: RTO, claims, reship, return pickups, return QC, undelivered items, platform losses,
admin returns-index). Quick-commerce refunds for missing/damaged items stay (Payments refunds). The seller payout
calculation keeps its current results until the fee slabs are removed in step 2.

1. Customer website (Decision D2): "/" is already a simple landing page (done in Chunk 1). Delete storefront pages product-index, product-show, cart,
   checkout-summary, order-*, address-index, support-*, dashboard, static-page is KEPT. Replace "/" with one simple
   Blade landing page (brand from packages/brand / Branding module, "download the app" + "list your shop" CTA).
   Keep legal static pages and grievance-officer. Remove customer web login/register/2FA/passkeys/settings pages
   (customers only use the app). Admin and seller web login stay.
2. Port onto customer_orders (as services under app/Orders/Services, rewritten — not the old classes):
   - Payments: Razorpay order create, signature verify, webhook, refunds, reconciliation (app/Payments).
     Point it at customer_orders / customer_order_transactions.
   - Coupons (app/Coupons): validation + apply in cart bill + who-pays field.
   - GST invoice + credit note PDFs for customer_orders.
   - Seller settlements/ledger/payouts (app/Settlements, app/Fees): commission per order item from customer_order_items.
     Remove courier shipping slabs from fee schedules.
   - Order alerts (app/Alerts) on customer_orders.
   - Helpdesk tickets (app/Helpdesk): link to customer_orders instead of orders.
3. Admin: make admin "app-orders" the only orders screen (rename route to admin.orders.*), with order detail,
   cancel, refund, assign rider. Delete old orders-index / orders-show / refunds that used old tables
   (or rewire refunds-index to the new refunds).
4. Seller web panel orders pages: point at customer_orders (items where listing.seller = this seller) or delete them
   if the seller app covers it — keep the web panel working for products and payments.
5. Delete the old tables' migrations, models, enums (OrderStatus/SellerOrderStatus if unused), tests.
6. Rewrite tests for the ported parts (Pest feature tests through the API): place COD order, place Razorpay order
   + verify, coupon applied, cancel + refund, settlement entry created on delivered.
```

**Claude verifies:** no reference to old tables/models remains, payment + coupon + refund flows tested, apps still match `packages/types`.

---

## Chunk 3 — Clean base migrations and seeders

Branch: `cleanup/3-fresh-schema`

```
Goal: replace the ~130 historical migrations with a small, readable base set (nothing is live, Decision D3).

1. After chunks 1–2, run migrate:fresh, then write new migrations grouped by area, one file per area, e.g.
   0001_core (users, admins, cache, jobs, sessions, permissions, activity log),
   0002_catalog (categories, verticals, vertical_attributes, brands, products, product_variants, product_images, listings, offers),
   0003_sellers, 0004_customers (addresses with lat/lng, api tokens), 0005_cart_orders, 0006_payments_refunds,
   0007_coupons, 0008_fees_settlements, 0009_delivery_riders, 0010_helpdesk, 0011_branding_content.
   Every foreign key, index, check constraint and default that exists today must exist after.
2. Prove it: dump the schema before (sqlite .schema of the old fresh DB) and after, diff them, and include the diff
   summary in your report. Only intentional differences are allowed (list them).
3. Seeders: DatabaseSeeder runs AdminRoleSeeder, AdminSeeder, StarterProductTypesSeeder, CatalogSeeder,
   OriginItemsSellersSeeder, GroceryProductSeeder, a demo rider, a demo customer. Delete seeders for removed features.
   Document demo logins in backend/README.md (local only).
```

**Claude verifies:** schema diff, migrate:fresh --seed, full test run.

---

## Chunk 4 — Separate seller and rider APIs, thin controllers

Branch: `cleanup/4-api-split`

```
Today seller and rider endpoints live under /api/v1/customer/seller/* and /api/v1/customer/rider/* using the
customer token, and controllers are huge (OrderController ~595 lines, SellerController ~549).

1. Routes: /api/v1/customer/*, /api/v1/seller/*, /api/v1/rider/* — three files under routes/api/.
   Each group has its own token middleware that checks the user's role (customer / seller staff / rider).
   A customer token must get 403 on seller and rider routes. Same OTP login, but the app sends which app it is
   ("app": "customer"|"seller"|"rider") and the token is scoped to it.
2. Move logic from controllers into services: CartService, CheckoutService, OrderService, SellerCatalogService,
   SellerOrderService, RiderService, DispatchService. Controllers only validate (FormRequest), call a service,
   return an API Resource. No controller method longer than ~25 lines.
3. Order status changes go through one OrderStateMachine with the allowed transitions:
   placed → accepted → picking → packed → rider_assigned → picked_up → arriving → delivered; cancelled; refunded.
   Seller, rider and admin all use it. Each change appends to timeline and fires an event.
4. Update packages/api (http.ts builds /api/v1/{app}/...; let each app pass its app name), packages/types,
   the mock handlers, and apps/seller + apps/rider + apps/customer to the new paths. npm run typecheck must pass.
5. Pest tests: auth per app, role isolation (403s), every state transition allowed/denied.
```

**Claude verifies:** route list, role isolation tests, apps typecheck, mock tests.

---

## Chunk 5 — SaaS foundation: merchants and stores (multi-tenant)

Branch: `saas/5-merchants-stores`

Spec first: the agent writes `docs/prompts/saas-tenancy.md` and **stops for owner approval** before coding.

```
Goal: let many local shops (kirana, pharmacy, bakery…) run on Sprynt (Decision D1: marketplace first).

Write the spec docs/prompts/saas-tenancy.md covering the points below, then STOP and wait for approval.

Tenancy: single database, `merchant_id` on every shop-owned table, a BelongsToMerchant trait with a global scope
that is always on for merchant users and off only for super-admin. Tests must prove merchant A can never read or
change merchant B's data (API + web panel).

New tables:
- merchants: business name, legal name, GSTIN, FSSAI, owner user, status (pending/active/suspended), plan_id,
  branding json (logo, colours — for white-label later), commission_bps.
- stores: merchant_id, name, address, lat, lng, delivery_radius_m (later polygon), opening hours json,
  is_open toggle, min_order_paise, delivery_fee_paise, small_cart_fee rules, handling_fee_paise, avg_prep_minutes.
- store_products: store_id, product_variant_id, price_paise, mrp_paise, stock_qty, max_per_order, is_active, shelf.
  (Replaces listings.stock for quick commerce; one price/stock per store.)
- store_staff: store_id, user_id, role (owner/manager/picker).
- riders get nullable merchant_id (shop's own rider) or null = Sprynt pool rider.
- customer_carts.store_id and customer_orders.store_id become real foreign keys to stores (today they are a free
  string from the X-Store-Id header).

Master catalogue: products/variants stay shared. A shopkeeper scans a barcode → if the product exists they only set
price + stock (creates store_products); if not, the product form creates it as "pending QC" for super-admin.

Customer app flow: location → GET /customer/stores/nearby (open stores whose radius covers the point, with ETA) →
home/catalogue/search filtered to that store's store_products → cart is per store → order belongs to the store.

Delivery: per store setting — own riders, Sprynt pool, or Shadowfax (DeliveryDispatcher already has providers).

Panels:
- Super-admin (existing /admin): merchants approve/suspend, stores, master catalogue QC, plans, all orders, payouts.
- Merchant panel (existing /seller, renamed "Store panel") + apps/seller: onboarding/KYC, stores, store products &
  stock, orders, staff, own riders, payouts.

Money: each merchant is paid via settlements (existing ledger) minus commission; leave Razorpay Route as an option
in the spec, do not build it yet.
```

**Claude verifies:** spec first, then the build: tenant isolation tests, nearby-stores API, per-store stock/price, apps.

---

## Chunk 6 — Plans and subscription billing (after chunk 5 is approved and verified)

Branch: `saas/6-billing`

```
Write docs/prompts/saas-billing.md first and stop for approval. Cover: plans table (name, monthly price paise,
commission_bps, limits: stores, products, staff, riders), free trial days, Razorpay Subscriptions for the monthly
fee, invoices with GST for the subscription, what happens when payment fails (grace days → store hidden from the
customer app, panel read-only), super-admin screens for plans and merchant subscriptions, plan limits enforced in
services with clear error messages.
```

---

## Verification checklist Claude runs after each chunk

1. `git diff dev...<branch> --stat` and read the diff
2. Grep the backend for every removed or renamed name
3. `php artisan migrate:fresh --seed`, `vendor/bin/pint --test`, PHPStan 0 errors, `php artisan test`
4. `php artisan route:list` loads and no route points at a missing class
5. Repo root: `npm run typecheck`, `npm test -w @sprynt/api`
6. Spot-check the admin and seller panels in the browser, and one API flow (OTP → cart → COD order → seller advance → rider deliver)
7. Fix what's wrong on the same branch, then report to the owner
