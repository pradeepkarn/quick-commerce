# Sprynt: project memory (handoff from planning session, 2026-11-28)

Read this first. It sums up every decision made so far. Ask the owner before changing any decision.

## What we are building
**Sprynt** (working name, may change later) is a **quick commerce app with 10-minute delivery**, with the same
features as Blinkit but our **own design, brand and wording**. Copy the features and flows, never the look or text.

## Decisions made
| Topic | Decision |
|---|---|
| Main focus | **Mobile apps**, built with **React Native + Expo** |
| Where the work happens | **Only in `D:\xampp\htdocs\sprynt`** (decided 2026-11-28). Sprynt is a fully separate project |
| Khilauna | **Totally separate. Never change it** (`D:\xampp\htdocs\khilauna.com\shop`, `pradeepkarn/shop`). It may be read for ideas (how it does OTP, Razorpay, paise money, sellers, fees, settlements), but no code, branch, database or file there is touched |
| What sells | **Anything** (decided 2026-11-28): groceries plus everything Khilauna sells (toys, decor, gifts…). Product form fields depend on the product type |
| Backend | **Copy of Khilauna's Laravel code** in `backend/`, fresh git history (decided 2026-11-28; Khilauna itself stays untouched). Deploy on **Lightsail**. Removed: makers, blog, Google Shopping feed. Shiprocket/Ekart go with the delivery spec. Keep: toy declarations/BIS, verticals, personalisation (owner will decide on it later) |
| Product form | One phone-friendly wizard for every product type; extra fields come from the product type (vertical): food, toys, decor… |
| Seller side | For now Khilauna's phone-friendly seller web panel. Later the seller side moves into the Expo app |
| Delivery partner | Owner wants **Shadowfax Hyperlocal** (https://www.shadowfax.in/hyperlocal) for delivery (2026-11-28). Decided: **alongside our own riders** (per order: own rider or Shadowfax). Keep Khilauna's carrier-driver design in the Shipping module, remove Shiprocket/Ekart drivers, add a Shadowfax driver later (needs their API docs + sandbox keys) |
| GitHub | One repo `pradeepkarn/sprynt` for apps + backend |
| Company seller | **OriginItems** is the first seller |
| Other sellers | Optional, **switched on/off by the owner in admin**. Build everything seller-aware from day one, launching with only OriginItems. Seller models: (A) seller stock kept in our dark store, (B) a local shop acts as a store and our rider picks up |
| Riders | Hired on **commission OR salary**. Each rider has `pay_type`. Commission = per order + per km + surge + incentives + tips. Salary = monthly + attendance/shifts + optional incentive + tips |
| Customer fees (decided 2026-11-30) | On app orders the **delivery fee, small-cart fee and handling fee all go to Sprynt** (platform revenue, on a separate Sprynt invoice to the customer). The **rider tip goes 100% to the rider**. The seller's invoice and ledger credit cover only the goods (item price minus commission and seller fees). GST treatment of the fees: confirm with the CA. A per-store "shop keeps the delivery fee" setting for SaaS shops with their own riders can come later (chunk 5) |
| Website (decided 2026-11-30) | Customers shop **only in the apps**. The web keeps the admin backoffice, the seller panel, a simple landing page and the legal pages |
| Cleanup plan | `docs/prompts/cleanup-and-saas.md`: chunk 1 done (commit 4369216, branch cleanup/1-remove-unused-modules); chunk 2 on branch cleanup/2-single-order-system. Product declarations (Legal Metrology) and the BIS switch are kept on purpose |
| Domain for backoffice | Not decided yet, can be any domain later |
| Brand | Name **Sprynt** (changeable). Keep the name in ONE brand config file. App IDs (final, never change): customer `com.originitems.quick`, rider `com.originitems.quick.rider`, store `com.originitems.quick.store` |
| Starter look (changeable) | Electric violet `#6C2BD9` + lime `#C6F432`. Tagline idea: "Sprynt — at your door in minutes" |

## Apps (one Expo monorepo)
- `apps/customer`: location → "delivering in X mins" check, OTP login, home (banners, categories, rails),
  category + sub-category, search, product, add/minus on cards, floating cart bar, cart (delivery / small-cart /
  handling fee, tip, coupon), addresses with a map pin, checkout (Razorpay UPI/card + COD), live tracking, orders, reorder, help
- `apps/rider`: OTP + KYC, online/offline, shifts, order popup accept/reject, pickup, navigate, delivery OTP,
  COD collection, background GPS, earnings (both pay types), payouts, SOS
- `apps/store` (picker): new order alert, pick list by shelf, barcode scan, packed, hand to rider, out-of-stock,
  stock in (GRN), low-stock and expiry alerts
- `packages/`: api client, types, UI kit, auth

Mobile stack: Expo SDK latest, TypeScript, Expo Router, TanStack Query, Zustand + MMKV, NativeWind,
react-native-maps, expo-location, expo-notifications, react-native-razorpay (dev build), EAS Build/Update, Sentry.

## What the backend must do (wherever it is built)
- `/api/v1` with token auth, route groups `customer/*`, `rider/*`, `store/*` (later `seller/*`), thin controllers
  calling services that the admin also uses, and tests
- Admin backoffice: catalogue, orders, stores, stock, riders, dispatch, fees, coupons, sellers, payouts, staff roles
- Core: phone OTP, catalogue (barcode, net quantity, weight, expiry), cart/checkout/orders, Razorpay + COD, coupons,
  reviews, helpdesk, branding, seller accounts/commission/settlements
- Quick commerce: dark stores + delivery polygons, stock per store, serviceability + ETA, fees (delivery/small cart/handling/surge/tip),
  fulfilment (picking/packing), rider accounts/KYC/shifts/pay rules/earnings/COD cash ledger, dispatch, live tracking (WebSockets + Redis),
  push tokens, the "allow sellers" switch
- Order statuses: placed → accepted → picking → packed → rider_assigned → picked_up → arriving → delivered (+ cancelled, refunded)
- Good habits to copy from Khilauna: money in paise as integers, ULIDs for order ids, UTC stored and shown in India time,
  modules with contracts/events, static analysis at 0 errors
- Hosting: shared hosting is not enough (needs queues, Redis, WebSockets) → Lightsail/VPS

## Order of work
1. ~~Audit the Laravel project~~ Done 2026-11-28 (`docs/audit-laravel.md`), now reference only, since Khilauna stays separate
2. ~~Write the API contract~~ Approved 2026-11-28: `docs/prompts/customer-api-contract.md` + `packages/types`
3. ~~Set up the Expo monorepo, theme and shared components~~ Done 2026-11-28: npm workspaces, Expo SDK 58, NativeWind 4,
   `packages/brand` (brand.json = the one brand file), `packages/ui`, `apps/customer` (kit preview screen). Needs Node ≥ 22.13
4. ~~Mock API layer~~ Done 2026-11-28: `packages/api` (typed `api.request('GET /home')`, HTTP + mock transports,
   `EXPO_PUBLIC_USE_MOCK`, mock OTP `123456`, 7 flow tests via `npm test -w @sprynt/api`)
5. Build the customer app UI on mocks → owner reviews on their phone
   - 5a done 2026-11-28: location, home, categories, category, collection, search, product, size picker, cart.
     Storage is expo-secure-store (works in Expo Go); MMKV waits for dev builds
   - 5b done 2026-11-28: OTP sign-in, Orders + Account tabs, addresses with map pin, checkout (COD + mock payment
     screen; real Razorpay SDK needs a dev build, step 8), order page with live tracking, cancel, rating, reorder, help tickets.
     Rule added to contract: an unknown/expired token always gets 401
6. Build the backend in `backend/` (Laravel, copied from Khilauna `73e684c`)
   - Chunk 1 done 2026-11-28: copied, own .env + fresh SQLite with test seed, APP_NAME=Sprynt, `composer ci:check` green (1916 tests)
   - Chunk 2 done 2026-11-28 (branch backend-removals): removed Google Shopping feed, blog, makers; ci:check green (1809 tests).
     Shiprocket/Ekart left switched off: removed later in the delivery spec (own riders + Shadowfax), since pricing and returns lean on them
   - Chunk 3 spec approved 2026-11-28: docs/prompts/product-form.md (P1 data, P2 form, P3 barcode scan, P4 admin)
   - P1 done 2026-11-28: food_mark, per-size net quantity, max_per_order (default 8), fssai_licence, requires_fssai,
     field group/help, StarterProductTypesSeeder (19 types; HSN/GST need CA check). ci:check green (1815 tests)
   - P2 implemented 2026-11-28: five-step seller form, brand in Details, grouped fields and help, food marks,
     per-size quantity and order limits, and FSSAI on Review. Starter pack sizes for atta, rice and dal.
     Verified with Pint, PHPStan (0 errors), and all 1817 backend tests. Windows required a temporary PHP file-read workaround outside the repo.
   - P3 implemented 2026-11-28: barcode lookup opens quick sell for an approved match, or carries a new code into the first size. Camera scanning uses the browser BarcodeDetector API and manual entry works as fallback. ZXing camera fallback for Safari remains pending: an install retry from Windows again failed with ENOTFOUND for registry.npmjs.org. Windows is a supported development environment; validating the camera on Safari requires an iPhone or Mac.
   - P4 implemented 2026-11-28: admins can require FSSAI per product type, assign attribute groups/help text, and review food marks, seller FSSAI licences, and net quantity per variant.
   - Step 7 started 2026-11-28: `GET /api/v1/customer/app/config`, OTP send/verify/logout, and `/me` GET/PATCH are implemented from the approved contract. Customer tokens are hashed at rest and expire after a configurable 90 days. Local OTP uses the log driver (`SMS_LOGIN_ENABLED=true`, `SMS_DRIVER=log`); the owner has no SMS gateway yet, so production phone login stays disabled until a provider is configured. Auth endpoints were not tested in this chunk.
   - Browse API started: categories and paginated category product cards use Laravel's catalog and marketplace-wide buy boxes. Focused catalog and auth tests passed. Store-specific availability and pricing await store inventory.
   - Product detail API added with seller-specific variants and declarations, photos, and similar products.
   - Search and home APIs added with relevance sorting, suggestions, categories and a New arrivals collection. Trending terms are empty until there is a source for them. Next: connect the Expo browse flow to Laravel and verify it locally.
7. Connect to the real API and test end to end
8. Then: store app → rider app → live map/push/auto dispatch → wallet/referral/offers → EAS builds → pilot with 1 store

## Ready catalogue (docs/prompts/catalogue-templates.md, approved 2026-12-07)
- Starter CSV in docs/catalogue/ (152 products, 223 sizes; no barcodes/MRPs/photos on purpose). Open Food Facts dropped by owner.
- Snap to add (T6) uses **Gemini only** (owner has a Gemini key, no Claude key); paid tier.
- T1 catalogue search built 2026-12-07 on branch catalogue/t1-search: GET /seller/catalogue + seller app "Add from catalogue".
- PHPStan fixed 2026-12-07 on the same branch (model @property types, tracking shape, seeder colour check): composer ci:check fully green (961 tests).

## How the owner likes to work
- Commit or push only when they say so. One chunk at a time, then stop, report and wait
- Agree a spec before big features (specs go in `docs/prompts/` in this project)
- Plain, short answers. Tables work well. Be honest about what was and wasn't tested

## To confirm with the owner first
- A GitHub repo for the Sprynt app (e.g. `pradeepkarn/sprynt-app`)
