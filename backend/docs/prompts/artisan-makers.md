# Artisan makers: buying from handmade makers without GST

Status (2026-11-22): A1–A3 merged to master and **switched on** on the live site (owner's go, 2026-11-21).
**A4 (maker's own page) approved 2026-11-22 and built in A4a–A4c** on branches `artisan-makers-a4a`, `-a4b`, `-a4c`
(each on the one before), not merged yet. Mobile and PIN sign-in; OTP added later, when a provider is set up.

Comes from the owner's claude.ai chat "Handmade soft toy artisans in India" (18–19 Nov 2026), whose code was written
for the old `pradeepkarn/khilauna` project and can't be used here. The decisions below are carried over; the build
reuses what this shop already has. The 28 makers to start with are in the owner's Claude Sheet "Handmade Soft Toy
Artisans – India".

## The model in one paragraph

Handmade makers who have **no GST** (rural artisans, women's self-help groups, tribal groups) don't sell on Khilauna
themselves. **Khilauna's company buys from them and sells to the customer under its own Haryana GST.** In this shop
that company already exists as the seller **Origin Items** (Faridabad, GSTIN on file), so a maker's products are
listings of Origin Items, and the maker is the **supplier** behind them. The customer only ever deals with Khilauna:
our invoice, our returns, our support. The maker gets a purchase voucher and is paid by us.

GST basis (owner's CA to confirm before the first purchase):
- Makers outside Haryana use the handicraft exemption: goods mainly made by hand, on the notified list (dolls and
  toys of textile, felt, crochet), maker's sales under ₹20 lakh a year, and a **PAN**. No reverse charge, no input
  credit.
- Makers inside Haryana may also be small local sellers under the ₹40 lakh limit (any category, factory toys need
  BIS).
- Khilauna invoices the customer at the product's GST rate (soft toys, heading 9503: 5%) and raises the e-way bill on
  the GST portal by hand when one is needed.

## Two settings per maker, kept apart

| Setting | Values | Decides |
|---|---|---|
| **Tax model** | `unregistered_handmade` (any state, handicraft categories only, "made by hand" declaration), `unregistered_local` (Haryana only, any category, BIS licence for factory toys) | who sells, the payout formula, the documents, which categories |
| **Is artisan** | yes / no | the "Handmade by …" badge, the maker's story page and the shop filter |

A GST-registered handmade brand stays a normal seller and can still be "artisan" for the badge. When a maker later
gets GST, they become a normal seller; their past orders keep the model they were placed under.

## How an order flows

1. A customer buys a maker's product (a listing of Origin Items). Nothing changes at checkout.
2. The order line saves the **maker, the maker's price and their payout** at that moment (`order_items`), so a later
   price change never touches it.
3. A **maker purchase order** is raised for each maker in the order: raised → in production → dispatched to
   Faridabad → received → QC passed / QC failed.
4. **QC passed**: the purchase is booked, with a **purchase voucher** (PDF) for the maker; the goods are ours.
   Origin Items packs and ships to the customer from Faridabad, by Ekart as today (no courier API).
5. The **payment is held** until the customer's return window closes after delivery, but **never later than 44 days
   after we received the goods** (MSME 45-day rule and income-tax section 43B(h)). A daily job moves it from on hold
   to due. If the customer order is never delivered, it is still due by the 44-day date.
6. Admin pays (UPI or bank, outside the site) and records it with the UTR.
7. A **customer return** becomes a **purchase return to the maker**: a **debit note** (PDF) that is deducted from the
   maker's next payout. Transit damage is a courier claim, not the maker's.

Ready stock: admin can also raise a purchase order with no customer order behind it (stock in Faridabad).

## What the maker's price means

The maker sets (or tells us) the **price the customer pays**, and sees what Khilauna will **buy it for**:

| ₹999 toy, 400 g | |
|---|---|
| Price to the customer | ₹999 |
| GST 5% (included) | −₹47.57 |
| Khilauna fee 15% (of the price after GST) | −₹142.71 |
| Payment gateway ~2% | −₹19.98 |
| GST 18% on the gateway charge (from A4b) | −₹3.60 |
| Shipping, fixed by weight slab (≤500 g) | −₹70.00 |
| **Khilauna buys it for** | **₹715.14** (₹718.74 before the gateway GST line) |

Rates (fee, gateway, slabs) are set in admin. The screen and documents always call it **our purchase price**, never a
commission taken from the maker's sale (that wording would make the maker the seller). A minimum price per category
stops a sale at a loss; a price change over 30% waits for admin.

## Phases

| Phase | What |
|---|---|
| **A1 Makers and consent** | `/sell-handmade` page (Hindi and English): name, mobile (required), alternate mobile and email (optional), what they make, district and state, 2–3 photos, and one consent tick. Saved with the consent wording, its version, language, IP, time and channel; one record per mobile. Admin → Makers: the leads, **Add maker** by hand (channel: phone call, visit, WhatsApp, paper, with an optional photo of a signed form; the admin's name saved), tax model and "is artisan", KYC for the first payment (PAN, Udyam number, bank, address, stored encrypted), and **Withdraw consent** (stops everything, deletes what the law lets us delete). An alert to the owner for each new lead. |
| **A2 Products and prices** | Link an Origin Items listing to its maker; the maker's price with the live **"Khilauna buys it for"** calculator; handicraft categories and the "made by hand" declaration for `unregistered_handmade`; the order line saves maker, price and payout. "Handmade by …" badge on the product, the maker's story page and a filter. |
| **A3 Purchase orders and payment** | Maker purchase orders and their statuses, QC, purchase voucher PDF, the hold and the 44-day cap with the daily job, payments with UTR, returns as debit notes deducted from the next payout, the maker's running balance, the owner's alerts (purchase order raised, QC failed, payment due). |
| **A4 Maker's own page (later)** | A simple mobile page in Hindi and English where the maker sees their products and prices with the calculator, orders to make, and payments. Needs mobile sign-in (OTP via SMS or WhatsApp, not set up yet). Until then admin enters prices and shares the figures. |

Each phase on its own branch, tested, merged only on the owner's go, switched off by a setting until then
(`ARTISAN_MAKERS_ENABLED=false`).

## Live stays untouched until it works (owner's rule, 2026-11-20)

1. **Own branch**: all work on `artisan-makers` (one branch per phase). Nothing reaches `master`, and so the live
   site, until the owner says so after testing.
2. **Switched off by default**: `ARTISAN_MAKERS_ENABLED=false`. While off, the module registers no pages, no admin
   menu, no listeners and no scheduled job: the site behaves exactly as today. A test proves it (its pages answer 404,
   an order raises no purchase order).
3. **Checkout is not changed**: the module only listens after an order is placed; any error there is logged and
   skipped, never stops an order or a payment.
4. **Database changes only add**: new tables and new empty columns, never a change to existing data. Each phase's
   migrations are first run on a throwaway copy of the live database on the server (as in L5a), with row counts
   compared, before they go live.
5. **Tested before merging**: the full test suite, PHPStan and Pint pass; the new flows are tested end to end; and
   the code merges cleanly with the `headless` branch.
6. **Switched on in steps**: after merging (still off), the owner switches it on in live `.env`; makers' products stay
   hidden from customers until each is approved in admin.
7. **No courier calls while testing** (owner's rule, 2026-11-20): the module never calls Ekart, Shiprocket or any
   other outside service (a test checks its code for it). Every automated test fails on any real outside request
   (`Http::preventStrayRequests()` in `tests/TestCase.php`), and the tests use the `fake` courier. The test copy on
   the server uses the `fake` courier too (`SHIPPING_CARRIER_DEFAULT=fake`, safe mode on), so testing never reaches
   the courier accounts; live keeps the real courier.
8. **Way back**: switching it off stops it at once; reverting the merge removes the code; the added tables are left
   alone and do no harm.

## As built (A1)

- Module `App\Makers` (`MakersServiceProvider`, registered from `AppServiceProvider`). Its routes
  (`app/Makers/routes.php`) are added only while `config('makers.enabled')` (`ARTISAN_MAKERS_ENABLED`) is on; after
  switching it on or off on the server, run `php artisan optimize` (routes are cached).
- Tables `makers` (lead → active → withdrawn; mobile unique; PAN, Udyam, bank and address encrypted) and
  `maker_consents` (one row per consent given or withdrawn, never edited: wording, version, language, channel, IP,
  admin, photo of a signed form). Only these two tables are new; nothing existing changes. Rehearsed on a throwaway
  copy of the live database (2026-11-20): only the two tables and the migration row were added.
- `/sell-handmade` (Hindi first, English toggle): name, group, mobile (required, +91/0 accepted), other mobile,
  email, craft, district, state, up to 3 photos (private disk), one consent tick with `MakerConsentText` (version
  `2026-11-20`). The same mobile again updates the maker and adds a consent row. Spam trap; 5 sign-ups an hour per
  address. `noindex, follow`.
- Admin → Makers (`makers.view`, `makers.manage`, in "Artisan Makers" next to Sellers): list with filters and search;
  **Add maker** with how they agreed (phone call, visit, WhatsApp, signed paper with photo), the consent text shown
  in the chosen language, a tick that the maker agreed, "mark active now"; the maker page: details, tax model (same
  state without GST only in Haryana), "show as artisan", notes, payment details (validated PAN, Udyam, account,
  IFSC, PIN; masked for viewers), consent history with the signed form, **Mark active**, **Withdraw consent** (deletes
  personal and payment details and photos; keeps name, mobile and the consent rows as proof).
- Owner's alert: "New maker sign-up" to the order-alert addresses when "New maker sign-ups" is ticked in Admin →
  Settings → Email → Order alerts (shown only while the module is on; tick it once, it is off for the existing
  setting).
- Tests: `tests/Feature/Makers/MakersTest.php` (off = no pages or menu, sign-up and consent, repeat sign-up, spam
  trap and hourly limit, admin add, validation and encryption, withdrawal, viewers masked).

## As built (A2)

Owner's answers (2026-11-20): the defaults. 15% fee on the price after GST, ~2% gateway on the price, shipping ₹70
up to 500 g and ₹110 up to 1 kg (₹40 per extra 500 g above), sold through **Origin Items** as the house seller.

- **Admin → Makers → Rates** (`maker_settings`, one row; `makers.manage` to save): house seller, fee %, gateway %,
  shipping slabs and the step above the last, the lowest payout allowed (₹50), and the product types that count as
  handicraft; a live example (₹999, 400 g, 5% → ₹718.74). Orders already placed keep the rates they were placed with.
- `PayoutCalculator`: price → GST at the product type's rate (Khilauna pays it) → fee on the price after GST →
  gateway on the price → fixed shipping by the variant's weight (no weight: the smallest slab, flagged) → **"Khilauna
  buys it for"**.
- **Products they supply** on the maker's page (`maker_listings`): search the house seller's listings and link one.
  Only for an active maker with a tax model; a handmade maker without GST only for handicraft types and with the
  "declared made by hand" tick (saved with the admin and time). Price to the customer with the live breakdown;
  **Save price** writes it on the listing (refreshes the product's price and buy box as usual), refused above the
  MRP or below the lowest payout. **Approve** shows "Handmade by …"; unlink keeps orders already placed.
- After an order is placed (`OrderPlaced`, only while switched on, never stops the order): each line of a maker's
  listing gets a `maker_order_items` row: maker, tax model, quantity, unit price paid, unit payout and the breakdown,
  fixed then. A3 builds the purchase orders and payments from these.
- Customers: "Handmade by {group or name}, {district, state}" next to "Sold by" on the product page
  (`<x-makers.handmade-badge>`, nothing while switched off or until approved), linking to **/makers/{slug}**: the
  maker's story and photo (entered by admin with the maker's agreement) and their approved products. Withdrawing
  consent removes the story, photo and badges.
- Not built from the spec here: a minimum price per category (a lowest payout instead) and holding big price changes
  for admin, which matter once makers set their own prices (A4).
- Rehearsed on a throwaway copy of the live database (2026-11-20): A1 and A2 together only added the five new tables.
- Tests: `tests/Feature/Makers/MakerProductsTest.php`.

## As built (A3)

Owner's answers (2026-11-20): **hold the full payment**, and **every customer return goes back to the maker** as a
purchase return.

- Tables (only new): `maker_purchase_orders` (MPO-2026-0001; raised → being made → sent → received → QC passed /
  QC failed, or cancelled before it is sent), `maker_purchase_order_lines` (pieces, payout each, pieces returned),
  `maker_ledger_entries` (purchase +, purchase return −, payment −) and `maker_document_sequences` (MPO, PV, DN per
  year).
- After an order is placed (switched on only, never stops the order): A2's maker lines, then **one purchase order
  per maker** for them, and the owner's alert "Purchase order … for …". A cancelled customer package cancels its
  purchase orders not yet sent. Admin can also **Order for stock** from a linked product.
- **QC passed** = bought: purchase voucher number (PV-2026-0001, printable at Admin → Makers → purchase order →
  Purchase voucher; buyer = the house seller with its GSTIN, supplier = the maker with PAN, "not registered under
  GST, no reverse charge"), and one purchase per line on the maker's account **on hold**, with a latest date of 44
  days after receipt. Stock purchases are due at once. **QC failed** needs a note, buys nothing, tells the owner.
- Daily at 06:30 (`makers:release-payments`, scheduled only while switched on): a held purchase becomes **due** when
  the customer's return window (`returns.default_return_window_days`, 7) has closed after delivery, or at the 44-day
  limit, whichever is first; the owner hears what became due.
- **Returns**: when a customer return pickup reaches us (`ReturnReceived`, new event in Returns), each maker line in
  it becomes a **purchase return**: debit note DN-2026-0001 (printable), taken off what we owe (below zero the maker
  owes us, taken from their next purchases). Admin can also record one by hand on the purchase order.
- **Payments**: on the maker's page, held / due now / paid, and **Record payment** (amount, UTR, date): only with PAN
  and bank details on file, never more than is due, each UTR once. The account lists every purchase, return and
  payment with its document.
- Admin → Makers → Purchase orders: list by status, and each purchase order's page with its steps.
- The owner's maker alerts are the "Makers" switch in Admin → Settings → Email → Order alerts.
- No courier or other outside service is called anywhere in the module.
- Rehearsed on a throwaway copy of the live database (2026-11-20): A1–A3 together only added the 9 new tables.
- Tests: `tests/Feature/Makers/MakerPurchasesTest.php`.

### Sign-up page switch (2026-11-21)

- Admin → Makers → Rates → **Sign-up page**: Open / Closed, with an optional message while closed (default: "Sign-ups
  are closed for now…", in Hindi or English). Saved on its own (`saveSignup`, `makers.manage`), new columns
  `maker_settings.signup_open` (default open) and `signup_closed_message`. Closed: `/sell-handmade` shows the
  message, no form, and a sign-up sent anyway is ignored. The rest of the module keeps working.
- Still to consider (owner asked, not built): time and per-mobile spam checks, a site-wide hourly cap that closes the
  form, "mark as spam" and blocked numbers, an nginx rate limit and fail2ban rule, Turnstile, OTP, Cloudflare.

## A4 Maker's own page (spec, 2026-11-22)

Owner's request: the maker sets **what they want to be paid**; Khilauna sets the **market price**; the maker sees what
they would get at that price and may lower their payout. Makers add their own products, but can change them only
before approval; after approval they can still change their payout. The sale stays with the house seller (Origin
Items, its GST, its invoice): the maker never gets a seller login and never sees customers.

Owner's answers (2026-11-22): sign in with **mobile + PIN** now (OTP later); a **lower** payout goes live at once, a
**higher** one waits for the owner; the **owner sets the market price** at review.

### Price sums: gateway charge with its GST (owner, 2026-11-22)

The payment gateway charges **2% plus 18% GST on that 2%** (2.36% of the price in all). `PayoutCalculator` gets a
separate line for the GST on the gateway charge, with a new setting in Admin → Makers → Rates, **GST on gateway
charge** (default 18%), next to the gateway %. Example (₹999, 400 g, 5% GST): gateway ₹19.98 + its GST ₹3.60, so
Khilauna buys it for ₹715.14 (was ₹718.74). Orders already placed keep the figures they were placed with. (CA to say
whether that GST can be claimed back as input credit; if so, set the setting to 0.)

The same sums run backwards for the maker: **customer price needed** for a payout = the lowest price (in whole rupees,
ending in 9) whose payout is at least what they asked.

### A4a Sign-in and home

- A maker added in admin (A1) gets a **PIN**: admin presses **Set PIN** on the maker's page, the system makes a
  6-digit PIN, shows it once to send on WhatsApp, and stores only its hash. **Reset PIN** does the same again.
- `/maker/login`: mobile and PIN. Its own guard (`maker`), separate from customers, sellers and admins. 5 wrong tries
  lock that mobile for 15 minutes (and a per-IP limit); the owner can unlock by resetting the PIN. On first sign-in
  the maker sets their own PIN. Withdrawn makers and makers without consent cannot sign in.
- Later, OTP by SMS or WhatsApp is added as a second way in, using `App\PhoneAuth` once a provider is set up.
- The maker's pages work on a phone, in Hindi and English (a switch at the top, remembered), large buttons, no
  customer data anywhere. Home: products by status, orders to make, money due and on hold.
- Only while the module is switched on; the maker pages answer 404 otherwise.

**As built (A4a, branch `artisan-makers-a4a`):**
- New empty columns on `makers` only (`pin_hash`, `pin_must_change`, `pin_set_at`, `pin_set_by_admin_id`,
  `pin_failed_attempts`, `pin_locked_until`, `last_signed_in_at`, `language`, `remember_token`); `Maker` is the user
  of the `maker` guard, which `MakersServiceProvider::register()` adds (config/auth.php is not touched).
- `MakerPinService`: issue (6 random digits, never easy ones like 111111, 123456 or the end of their mobile; only for
  an active maker; signs out other phones), attempt (same "not right" answer for an unknown mobile, a lead or
  withdrawn maker and a wrong PIN; 5 wrong → locked 15 minutes), change (maker's own PIN).
- Admin → Makers → a maker → **Their own page (sign-in)**: status, last sign-in, lock, **Set PIN / New PIN**
  (`makers.manage`; logged without the PIN), the PIN shown once with a message to paste into WhatsApp.
- `/maker/login` (also 20 tries per 15 minutes per IP, and "stay signed in on this phone"), `/maker/pin`, `/maker`
  (money on hold / to be paid / paid, open purchase orders and pieces, their products and whether on sale), Hindi by
  default with an English switch (`MakerText`), sign out that leaves a customer or admin on the same browser signed in.
  `EnsureMakerSignedIn` sends a maker with an admin PIN to choose their own first, and signs a phone out when the PIN
  changed or the maker is no longer active; actions on the pages check the same (`EnsureMakerSignedIn::current()`).
- Withdrawing consent removes the PIN.
- Rehearsed on a throwaway copy of the live database (2026-11-22): only the 9 new `makers` columns were added, no
  table's row count changed (apart from the migrations record).
- Tests: `tests/Feature/Makers/MakerSignInTest.php`.

### A4b Products and payout

- **Add a product** (new table `maker_submissions`): photos from the phone camera (3–8, checked like sellers'
  uploads), name, short description, size, weight, what it is made of, product type (handicraft types only for a
  handmade maker without GST), pieces they can make a month, days to make one, the "made by hand" declaration, and
  **"I want to get ₹___"**. As they type the payout, the page shows the **customer price needed** and the full sum
  (GST, Khilauna fee, gateway and its GST, shipping).
- Statuses: draft → sent for review → changes asked (with the owner's note) → approved / not accepted. The maker can
  change everything while it is a draft or changes are asked, and **Send for review**. After that, details and
  photos are locked.
- **Review** (Admin → Makers → Products to review, `makers.manage`): edit title, description, category and photos,
  and set the **market price**. The maker then sees:
  "You asked ₹800 → the customer would pay ₹1,199. Market price ₹999 → **you would get ₹715**", with **Accept ₹715**
  or **Keep my ₹800**. Accept: the owner can approve and it goes on sale at the market price. Keep: the owner decides
  (sell at the maker's price, or not accept).
- **Approve** creates the product and its listing under the house seller (photos, variant with weight, the agreed
  price, stock = pieces a month), links it to the maker (`maker_listings`, A2) and shows "Handmade by …". The product
  still passes the usual catalogue checks; nothing reaches customers before approval.
- **After approval the maker can change only**: their payout, pieces available, and pause / restart. A **lower**
  payout goes live at once (the customer price is worked out again from the new payout, rounded as above, never
  above the MRP); a **higher** payout, or a change over 30%, waits for the owner's OK. Every change is kept with who
  and when. Orders already placed keep the payout fixed on their order line (A2).
- The owner hears about new submissions and payout changes (the "Makers" order alert).

**As built (A4b, branch `artisan-makers-a4b`):**
- Database (only new): `maker_settings.gateway_gst_percent` (18), `maker_listings.agreed_payout_paise`, and the tables
  `maker_submissions` and `maker_payout_changes`.
- `PayoutCalculator`: a `gateway_gst` line (Rates → "GST on the gateway charge", shown in every breakdown), and
  `priceForPayout()` (the lowest price in whole rupees ending in 9 that gives at least the payout). The worked example
  is now ₹715.14.
- `MakerSubmissionService`: draft (photos on the private disk, up to 8; a handmade maker without GST sees only the
  handicraft types), send (title, description of 20+ letters, type, packed weight, pieces a month and days to make,
  3+ photos, payout at least the lowest allowed, the made-by-hand tick), admin edits / market price / changes asked /
  not accepted, the maker's answer, and **approve**: a product of the house seller (title, description, highlights
  "Handmade by … in …", made of, size; net quantity 1 piece), the photos copied to the public product images (first
  is main), a variant with the packed weight, the declaration (India; manufacturer the maker's group or name and
  district, state; the marketplace's consumer care), a listing (SKU `MKR-{maker}-{submission}`, MRP = price, stock =
  pieces a month, active), the product approved through `Product::approve`, and the maker link approved with the
  agreed payout. Then: payout changes (lower by up to 30% at once, otherwise waiting; one waiting at a time; the
  owner approves (raising the MRP when needed) or declines), pieces ready to sell, and stop / start selling (the
  seller pause, so the Google feed keeps it as out of stock).
- Maker pages: `/maker/products`, `/maker/products/new`, `/maker/products/{id}` (live "the customer would pay" sum,
  photos straight from the phone camera, the market price answer), `/maker/on-sale/{id}` (payout, pieces, pause).
  Photos of their own products only (`/maker/photos/…`).
- Admin: Makers → **Products to review** (with a count), `/admin/makers/products` (filters, payout changes waiting
  with Approve / Decline) and the review page (photos, words and type, market price with what the maker would get,
  brand, sell at the market or the maker's price, ask for changes, not accept). Owner alerts for a new product, the
  maker's answer and a payout change waiting.
- Rehearsed with A4a on a throwaway copy of the live database (2026-11-22): only `maker_settings.gateway_gst_percent`, the
  two new empty tables (and A4a's columns) were added; no row count changed.
- Tests: `tests/Feature/Makers/MakerOwnProductsTest.php`.

### A4c Orders and money (view only)

- Orders to make: the maker's purchase orders (A3) with pieces, payout, the date to send by and their status; the
  maker can mark "being made" and "sent" (with a courier name and tracking number typed by hand).
- Money: on hold (with the date it becomes due), due, paid (with UTR and date) and returns taken off, with the
  purchase vouchers and debit notes to download.

**As built (A4c, branch `artisan-makers-a4c`):**
- New empty columns on `maker_purchase_orders`: `courier_name`, `tracking_number`, `updated_by` (maker | admin).
- `MakerPurchaseService::markByMaker()`: on their own open purchase orders the maker marks "being made", or "sent"
  with a courier name (required) and tracking number (optional); the owner gets an alert "… sent MPO-…". Once sent,
  only admin moves it on (received, QC). The admin purchase order page shows the courier, tracking and "marked by the
  maker".
- `MakerPurchaseOrder::sendBy()`: raised + the longest "days to make one" the maker gave for its products (A4b), or 7
  days.
- Maker pages: `/maker/orders` (open ones by date to send, late ones in red, then earlier ones), `/maker/orders/{id}`
  (pieces, payout each and in all, where to send: the house seller's pickup address, the two buttons, the QC note
  when it failed, the voucher), `/maker/money` (on hold / to be paid / paid, then every entry: bought with the date it
  is held until, returned by a customer, paid with the UTR, and the voucher or debit note to download). The home page
  links to both. Documents only for the maker's own (`/maker/documents/…`), with a back link to their money page.
- No customer name, phone or address anywhere on the maker's pages.
- Rehearsed A4a–A4c together on a throwaway copy of the live database (2026-11-22): only the new columns and the two
  new empty tables were added; no row count changed.
- Tests: in `tests/Feature/Makers/MakerOwnProductsTest.php` (A4c section).

**English only (owner, 2026-11-22):** what customers or documents show must be in English letters. The maker's
product name, details, size and material (sending is refused with "need_english"; admin edits too), and on the
sign-up form and admin's maker details: name, group name, what they make and district. Digits, spaces, ₹ and
punctuation are fine; any letter outside the Latin script is not (`MakerSubmissionService::isEnglish`). Both forms
say so at the top, in Hindi too, with English examples.

### Rules carried over

Built on its own branch per phase, switched off until merged and tried, tested, rehearsed on a throwaway copy of the
live database (only new tables and columns), no courier or outside calls in tests, and checkout never changed.

## A5 Maker's seller, review in the seller account, shipping from the artisan (spec, 2026-11-23)

Owner's decisions (2026-11-23):
- **Each maker is attached to a seller account of the owner's choice** (not only the one house seller). That seller
  sells the maker's products under its own GSTIN and invoices; the maker is its supplier.
- **Approving a maker's product does not put it live.** It goes to that seller's account as a draft; the seller's
  team edits the details and images and submits it to the normal product QC; it is live only after admin approves it
  there.
- **The artisan sets their own pickup address** on their page, and their products ship from there on the seller's
  behalf (the artisan packs and hands it to the courier). The bill is the seller's tax invoice (e.g. Origin Items,
  Faridabad, Haryana GSTIN). The goods leave the supplier's own premises ("bill from / dispatch from"), so the seller
  needs no registration in the artisan's state (owner's CA to confirm the invoice and e-way bill wording once).

### A5a The maker's seller, and approval into the seller's draft

- New column `makers.seller_profile_id` (nullable): set on the maker's admin page ("Sells through"), any approved
  seller **with a GSTIN**; empty = the default seller in Makers → Rates (today's "house seller", renamed "Default
  seller"). Changing it applies to products approved afterwards; products already made stay with their seller.
- Everywhere the module used the house seller, it uses **the maker's seller**: linking listings (A2), the purchase
  voucher and debit note's buyer (A3), the artisan's "send to" address (A4c), the review page.
- **Approve** on Makers → Products to review becomes **"Send to {seller}'s products"** (with the brand and price
  choice as now). It creates the product in that seller's account **as a draft** (product and variant in draft, the
  listing ready with the agreed price and stock, the declaration, the maker's photos), links it to the maker with the
  agreed payout, and marks the submission "sent to seller". Nothing reaches customers.
- The seller sees it in **My Products** with a "Handmade by {maker}" note and **Continue draft**, which opens **the
  same Add Product wizard they use for their own products, with every step** (owner, 2026-11-23): category and
  brand, photos and video, title, description, highlights and specs (the product type's attributes), variants,
  price, MRP, stock and weight, declarations, personalisation, and the AI help where it is switched on for that
  seller. The artisan's photos, words, size, material, packed weight, price and stock are already filled in. The
  price step shows a warning: the maker's payout follows the price (they get ₹… at this price). The product type
  stays one the maker may supply (a handicraft type for a handmade maker without GST). Built on the existing draft
  flow (My Products → Drafts → Continue, `seller.products.create?draft={id}`), not a new editor.
- The seller **submits for QC**; admin approves it in the normal product QC; on approval the maker link is approved
  ("Handmade by …" shows) and the artisan's page shows it "On sale". Admin rejecting it in QC sends it back to the
  seller, not the maker.
- The artisan sees the stages: sent for review → with the seller → on sale.

**As built (A5a, branch `artisan-makers-a5a`):**
- New column `makers.seller_profile_id`; `Maker::sellerProfileId()` (theirs, else the Rates default seller). Admin →
  Makers → a maker → "Sells through" (approved sellers with a GSTIN only, `makers.manage`, logged). Rates calls the
  house seller "Default seller".
- The maker's seller is used for linking listings (A2), the voucher and debit note buyer, the artisan's "send to"
  address and the listing search on the maker's page.
- Products to review: **"Send to {seller}'s products"** makes a draft product, draft variant and **draft listing**
  in that seller's account, the maker link (not yet showing "Handmade by") with the agreed payout, and the submission
  `sent_to_seller` (artisan sees "Approved: being prepared for sale"). Admin's product QC approval activates the
  draft listing as for any product, and `MakerSubmissionService::productWentLive()` (listener on product approval in
  `MakersServiceProvider`) shows "Handmade by …" and marks the submission approved. Products linked by hand (A2) are
  not touched by it.
- Seller side: the draft opens with Continue in the usual Add Product wizard, with a "Handmade by …" note and what the
  maker gets at the current price (`MakerProductService::makerNoteFor()`); My Products shows "Handmade by …" on such
  drafts.
- Tests: `tests/Feature/Makers/MakerOwnProductsTest.php` (A5a: draft → wizard → QC → live; per-maker seller and the
  voucher's buyer).

### A5b The artisan's pickup address

- On their page, **"My pickup address"**: name on the parcel, address line, landmark, city, district, state, PIN
  code, and a phone number the courier can call (English letters, Indian PIN and mobile checked). Saved on the maker
  (new columns, encrypted like their other details), with when it changed.
- Admin sees it on the maker's page and can correct it. A change applies to packages not yet booked with the courier;
  packages already booked keep the address on their label.
- Until an address is saved, the artisan's products ship as today (to the seller, then on).

**As built (A5b, branch `artisan-makers-a5b`):**
- New columns on `makers`: `pickup_name`, `pickup_address` (encrypted), `pickup_landmark` (encrypted), `pickup_city`,
  `pickup_district`, `pickup_state`, `pickup_pincode`, `pickup_phone` (encrypted), `pickup_updated_at`; they are
  personal details, so withdrawing consent clears them. `Maker::hasPickupAddress()`, `pickupAddressLine()`.
- `MakerService::savePickupAddress()`: English letters for name, street, landmark, town and district; a state from
  the list; a 6-digit PIN code; a 10-digit mobile (typed with +91 or spaces is fine); messages in Hindi or English.
- Artisan: `/maker/pickup` "My pickup address" (filled at first with their group name, district, state and mobile),
  and a card on their home page showing it or asking for it.
- Admin: the maker's page shows and corrects it ("Pickup address", `makers.manage`, logged without the street).
- Nothing uses it for shipping yet: that is A5c.
- Tests: `tests/Feature/Makers/MakerOwnProductsTest.php` (A5b).

### A5c Shipping from the artisan (switch per maker: "Ships from their own address")

- When an order has a maker's product whose maker ships from their own address, that product gets **its own package**
  (seller order) for the same seller, with the **pickup address snapshot taken from the maker's address** (courier
  warehouse registered for that address as for any second address of a seller). Other products of the seller stay in
  the seller's usual package. The tax invoice is the seller's, as for any package.
- The artisan's "Orders to make" shows these as **"Pack and hand to the courier"**: what to pack, by when, and when
  the seller (or admin) has booked the courier: **print the label and the invoice** from their page; **"Handed to
  courier"** marks it shipped. The seller and admin see these packages in their usual lists, marked "Ships from
  {maker}, {district}".
- Booking the courier stays with the seller or admin (their courier account); the artisan never sees courier
  settings or customer details beyond what is printed on the label.
- **Money:** no receiving or QC in the seller's warehouse for these. The purchase is booked when the courier picks
  the package up (the purchase voucher is made then), held until the return window ends (44-day cap) as now.
- **Returns and RTO** go back to the maker's pickup address; a customer return becomes a purchase return (debit note)
  as now.
- Off for a maker: everything works as before (the maker sends to the seller, who receives, checks and ships).

**As built (A5c, branch `artisan-makers-a5c`):**
- New columns: `makers.ships_from_own_address` (off), `maker_purchase_orders.seller_order_id` (string, a ULID) and
  `ships_direct`.
- Orders: `PackagePickupInterface` (default `UsualPackagePickup`: none; the makers module binds `MakerPackagePickup`
  while on). At checkout a product whose live maker link belongs to a maker switched on, with a saved pickup address,
  goes in its own package of the same seller: pickup snapshot = the maker's address, with the maker as the courier's
  contact (`SellerPickupSnapshot::contactName` / `contactPhone`, the phone encrypted in the snapshot; the courier
  warehouse is registered for that address under the seller as for any second address), and `invoice_supplier` = the
  seller's own registered details, so the invoice, its address and IGST/CGST follow the seller's GSTIN state.
- Purchase orders: one per such package (`ships_direct`, `seller_order_id`). The artisan's order page says "Pack it
  and hand it to the courier", shows "Khilauna is booking the courier" until the label is saved, then **Print the
  courier label** (only a label saved at booking, through `PackageLabelLookupInterface`, never fetched from a courier)
  and **Print the invoice** (the seller's tax invoice, `TaxDocumentController::invoiceView`), and **I have handed it
  to the courier** (owner alert). When the package is shipped (`SellerOrderShipped`), the purchase is booked with its
  voucher and held as usual (`MakerPurchaseService::shippedDirect`).
- Returns and RTO go to the package's pickup address (the maker), as for any package; a received return is a
  purchase return as before. A cancelled package cancels its purchase order as before.
- Admin → the maker's page → "Ships from their own address" (needs a saved pickup address). Only new orders.
- Tests: `tests/Feature/Makers/MakerOwnProductsTest.php` (A5c).

### Rules carried over

Each part on its own branch, switched off or invisible until merged and tried, only new columns, rehearsed on a
throwaway copy of the live database, no courier calls in tests (`Http::preventStrayRequests()`, fake carrier).

## Reused, not rebuilt

- Seller **Origin Items** for the listings, invoices (its GST tax invoice and credit notes) and shipping.
- Returns, credit notes and the return window from Returns; the delivered date from Shipping.
- Consent record pattern from Insights and Brevo (wording version, time, never edited).
- The PDF set-up used for tax invoices; the order alerts (R3) for the owner's emails.
- Encrypted fields as for sellers' PAN and bank details.

## Not in this plan

- Makers shipping straight to customers (bill-to-ship-to). Possible later for custom pieces on our own site only;
  needs an e-way bill per order. Everything goes through Faridabad for now.
- E-way bills from the site (raised on the GST portal by hand) and automatic bank payouts.
- Marketplaces (Flipkart, Amazon): they collect only from a registered address, which Faridabad is.

## Open questions for the owner

1. **Khilauna's fee and rates**: 15% fee, ~2% gateway, and the shipping slabs (₹70 up to 500 g, ₹110 up to 1 kg)?
2. **Payment hold**: hold all of it until the return window closes (as decided in the chat), or pay part at QC?
3. **Returns**: every customer return goes back to the maker, or only defects (stitching, loose eyes, wrong item),
   with "didn't like it" returns kept as our stock?
4. **Which seller account sells these**: Origin Items (recommended), or a new house seller only for handmade?
5. **BIS**: the CA's answer on whether toys sold under our brand need our own BIS licence. Until then, list only
   makers' toys that are exempt as their own handmade work.
6. **Product GST rate and HSN**: already set per product type (verticals have `hsn_code` and `gst_rate`, and order
   lines keep them). Check that the soft-toy types are 9503 at 5% with the CA.
