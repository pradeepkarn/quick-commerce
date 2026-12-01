# Exports — spec

Source of truth for seller report exports (`App\Exports`). A seller picks a report and a date range, the file is
built in the background, and it waits on a Reports page to download as CSV. Seller side first. The admin side
(phase E4) reuses the same engine and reports with no per-seller limit.

## Phases

Status (2026-11-06): E1, E2, E3a credit notes and the tax invoice pushed. E3c GST reports built. E4 (admin side)
not started.

- **E1:** the export engine, the seller Reports page, and the money reports: Settlements, Payouts, Ledger.
- **E2:** Orders and Returns (including RTO) reports, plus "Export" buttons on the seller Orders and Returns pages.
- **E3:** credit notes, then GST and TCS reports, following "Tax rules for E3" at the end.
- **E4:** admin side: the same reports across all sellers or one, plus admin-only reports (commission earned, TCS
  to remit, payouts paid). Its own spec section is written when E1–E3 are done.

## Today (what we build on)

- Seller pages: `orders-index` / `orders-show`, `payments-index` (payouts), and `payments-statement` (monthly
  totals on screen, printable). No CSV download anywhere in the app yet.
- Money tables, all amounts in paise:
  - `seller_ledger_entries`: signed amount per seller and type (`sale`, `commission`, `closing_fee`,
    `shipping_fee`, `collection_fee`, `gst_on_fees`, `tcs`, `tds`, `reversal`, `payout`, `adjustment`). This is
    the record of what was credited and debited.
  - `seller_order_settlements`: one row per seller order (and per reship/return kind), with gross, deductions,
    net, status, hold until, payout.
  - `seller_payouts` / `seller_payout_batches`: one payout per seller per batch, with masked bank account and UTR.
  - `order_item_fee_snapshots`: fee breakdown per order item when the order was placed.
- Order tables: `orders`, `seller_orders` (status dates, invoice number and date, seller GSTIN and pickup state),
  `order_items` (SKU, UPID, title, qty, MRP, price, HSN, GST rate and amount), `shipments` (AWB, provider, COD).
- Returns: `return_requests` + `return_request_items`, `rto_intake_reports`, `undelivered_items`,
  `courier_claims`. Refunds: `customer_refunds` + `customer_refund_items`.
- Modules are kept apart and architecture tests enforce it (`tests/Feature/Architecture/*DecouplingTest.php`).
  Exports must not reach into other modules' models.
- Shared hosting: there is no queue worker on staging (checked 2026-11-06). Cron runs only `schedule:run`, so an
  export stays "Waiting" until someone runs `php artisan queue:work --stop-when-empty`. With a worker running every
  minute (a cron line, or the scheduler starting one), a report would be ready in about a minute.
- The customer's phone number is hidden from sellers (`orders-show` tells them to contact support). Exports keep
  it hidden.

## Decisions

1. **Each module builds its own reports.** `App\Exports` defines an `ExportReport` contract and runs it. The rows
   come from a report class inside the module that owns the data: `App\Settlements\Exports\…`,
   `App\Orders\Exports\…`, `App\Returns\Exports\…`. Reports are registered in a config list
   (`exports.reports`) keyed by a short name (`settlements`, `payouts`, `ledger`, `orders`, `returns`, `rto`,
   `gst_sales`, `tcs`). `App\Exports` never queries another module's tables. Add an
   `ExportsDecouplingTest` for this.
2. **The contract.** A report gives its key, a label, a short plain description, its filters (always a date
   range, plus optional ones such as status), its column headings, and a generator of rows:
   `rows(ExportScope $scope, array $filters): iterable<list<scalar|null>>`. `ExportScope` holds the seller
   profile id. In E4 it can be "all sellers" (null) for admins. Every report query starts from the scope, so a
   report can't forget the seller limit.
3. **Always in the background.** A request creates an `exports` row (`queued`) and dispatches
   `GenerateExport`. Nothing is built during the web request, even small reports, so there is one code path.
4. **Reading in chunks, writing as it goes.** Rows are read in chunks of 500 (`lazyById` / `chunkById`) and
   written straight to the file with `fputcsv`. The whole report is never held in memory. A report over
   200,000 rows stops with "Too many rows. Choose a shorter date range."
5. **The file format** (fixed, so sellers can paste exports into their own sheets or Tally):
   - CSV, UTF-8 with a BOM so Excel shows ₹ and Hindi text correctly, comma separated, header row first.
   - Money in rupees with 2 decimals and no symbol (`1234.50`). Never paise.
   - Dates and times in the display timezone (`Asia/Kolkata`) as `2026-11-06 14:05`. Dates alone as `2026-11-06`.
   - Order numbers, SKUs, AWBs, pincodes and GSTINs written exactly as stored. A CSV can't make Excel treat a cell
     as text without a formula, so a SKU like `00123` loses its zeros when opened by double-click. Importing through
     Excel's Data → From Text keeps them. Indian pincodes never start with 0.
   - Enum values written as their human label ("Delivered", not `delivered`).
   - **Formula injection guard:** a cell starting with `=`, `+`, `-`, `@`, tab or carriage return gets a leading
     `'`. Titles, SKUs and notes are typed by sellers and customers, so this matters. Negative amounts are
     numbers we write ourselves and stay plain negative numbers.
6. **Date ranges.** Picked in IST and converted to UTC for queries (as `payments-statement` does). Presets:
   this month, last month, last 7 days, last 30 days, this financial year, custom. Maximum 366 days. The default
   is last month, since that's what accountants ask for.
7. **Limits.** At most 3 exports per seller queued or running at once. A request identical to one still
   queued, running, or finished in the last 10 minutes (same report, filters and range) opens that one instead
   of making a duplicate.
8. **Storage.** Files go on the private `local` disk at `exports/{seller_profile_id}/{export_id}.csv`, never under
   `public`. They're downloaded through a controller route that checks the export belongs to the signed-in
   seller (`ExportPolicy`) and streams the file named `khilauna-{report}-{from}-{to}.csv`. Downloading sets
   `downloaded_at` the first time.
9. **Expiry.** Files are kept 30 days. A daily `exports:prune` command deletes expired files and marks the rows
   `expired`, but keeps the rows so the list still shows history ("Expired, request again"). The command also
   marks exports stuck in `running` for over an hour as `failed`, so a job killed on shared hosting doesn't
   block the 3-export limit.
10. **Failures.** A failed job sets `failed` with a short message the seller can understand. The exception goes
    to the log, never to the page. The job tries once (`$tries = 1`). The seller can press "Try again", which
    makes a new export.
11. **Who can export.** The signed-in user's own seller profile, approved or suspended (the same
    `ensure.seller.orders` group as Orders and Payments). A suspended seller still needs their payments and tax
    records. Admins can't use the seller Reports page.
12. **Buyer data (data minimisation).** Reports carry the buyer's city, state and pincode (needed for place of
    supply and courier checks) and nothing else about the buyer: no name, street address, phone or email. The
    seller already sees the full address on screen to pack the order.
13. **Telling the seller it's ready.** The Reports page polls every 5 seconds while any export is queued or
    running. No email in E1. Add one later if sellers ask.

## Data

`exports` table:

| column | type | notes |
|---|---|---|
| `id` | ulid | primary key |
| `seller_profile_id` | unsignedBigInteger, nullable, index | null only for admin exports (E4) |
| `requested_by_type` | string(20) | `user` or `admin` |
| `requested_by_id` | unsignedBigInteger | |
| `report` | string(40) | report key |
| `filters` | json | `{from, to, status?, …}`, dates as IST `Y-m-d` |
| `status` | string(20), index | `queued`, `running`, `ready`, `failed`, `expired` |
| `row_count` | unsignedInteger, nullable | |
| `file_path` | string, nullable | |
| `file_size` | unsignedBigInteger, nullable | bytes |
| `error` | string, nullable | seller-facing message |
| `started_at`, `finished_at`, `expires_at`, `downloaded_at` | timestamp, nullable | |
| timestamps | | |

Index `(seller_profile_id, created_at)`. Remember the earlier ULID lesson: any other table pointing at
`exports.id` must use a string column.

## Seller page

- New "Reports" item in the seller sidebar, at route `seller.reports.index` (`pages::seller.reports-index`).
- Top of the page: "New report" with a report picker (label and the one-line description), a date range preset
  or custom range, and the report's own filters, then "Create report".
- Below: "Your reports", newest first, 20 per page. Columns: report, date range, requested, status (with row
  count and size when ready), and a Download button. Failed rows show the message and "Try again". Expired rows
  show "Request again".
- E2 adds "Export" buttons on `orders-index` (Orders, or Returns on its Returns tab) and `payments-index`
  (Settlements). They open the Reports page with that report picked (`?report=`). They never build a file
  themselves, and they don't carry the page's other filters.

## Reports

Every report has the seller scope (decision 2) and the date range filter. Columns are listed in order.

### E1: Settlements (`settlements`, owner: Settlements)

One row per `seller_order_settlements` row whose `created_at` falls in the range (the same rule as
`payments-statement`, so the totals agree). `void` rows are left out unless the filter "Include void" is on.

Order number, Seller order ID, Kind (Order / Reship / …), Invoice number, Order date, Delivered date, Gross
amount, Commission, Closing fee, Shipping fee, Collection fee, GST on fees, TCS, TDS, Total deductions, Net payout,
Claimable credits, Status, Hold until, Payout batch, UTR, Paid on.

The fee columns are summed from that seller order's ledger entries by type, so they match what was actually
debited. Order number, invoice number and dates come through an Orders contract (add
`SellerOrderExportLookupInterface` with a batched `forSellerOrders(array $ids)`; one call per chunk, never per
row).

### E1: Payouts (`payouts`, owner: Settlements)

One row per `seller_payouts` row created in the range: Payout date, Batch number, Gross settlement, Carried
balance deduction, Net amount, Status, Bank account (masked), IFSC, UTR, Paid on, Failure reason.

### E1: Ledger (`ledger`, owner: Settlements)

Every `seller_ledger_entries` row in the range, oldest first: Date, Type, Description, Order number, Seller
order ID, SKU, Amount (signed: credit +, debit −), Payout batch, Running balance. The running balance starts from
the sum of all entries before the range, so it continues from the previous month's file. This is the report
that answers "why did I get ₹X?".

### E2: Orders (`orders`, owner: Orders)

One row per order item on the seller's seller orders placed in the range, leaving out orders still awaiting online
payment (`visibleToSeller`). Option: leave out cancelled orders. Filtering by status or payment type is left to
the spreadsheet, since options are on/off only.

Order number, Seller order ID, Order date, Status, Invoice number, Invoice date, SKU, UPID, Product, Variant,
Qty, MRP, Unit price, Line total, Coupon discount (`order_items.coupon_discount_amount`), Coupon funded by, HSN, GST rate, GST amount, Payment type, Ship to city,
Ship to state, Ship to pincode, Courier, AWB, Confirmed on, Packed on, Shipped on, Delivered on, Cancelled on,
Cancellation reason, Cancelled by (Customer / Seller / Admin / System).

Courier and AWB (the first forward shipment) come through `App\Orders\Contracts\OrderShipmentExportLookupInterface`,
implemented by Shipping's `ShipmentExportLookupAdapter`, one call per chunk.

### E2: Returns (`returns`, owner: Returns)

One row per `return_request_items` row on return requests created in the range. No options.

Return ID, Order number, Requested on, Reason, Customer wants (Refund / Replacement), Status, SKU, Product,
Units, Received on, Your condition report, QC result, QC outcome, Fault, Refund amount, Refund status, Refunded
on, Replacement order, Closed reason.

Customer notes and photos are left out; the seller's own condition notes are in. Return requests carry no seller
column, so the seller limit is a `whereIn` on the seller's seller order ids. That query, order numbers, items and
refunds all come through `App\Returns\Contracts\ReturnsOrderExportLookupInterface`, implemented by Orders. The
refund amount is for the whole return, repeated on each of its items.

### E2: RTO and undelivered (`rto`, owner: Returns)

One row per RTO intake report or undelivered item in the range: Seller order ID, Order number, AWB, Type (RTO /
Undelivered), Date, Units, Your condition report, Admin decision, Resolution (Refund / Reship / Lost), Courier
claim number, Claim status, Claim amount, Borne by. RTO rows come first, then undelivered items. A shipment with
several claims gets them joined with "; " and the amounts added up. AWBs come through
`App\Returns\Contracts\ReturnsShipmentExportLookupInterface` (Shipping), and both shipment lookups share
`App\Shared\DTOs\ShipmentRefDto`.

### E3c: GST sales (`gst_sales`, owner: Orders). Built 2026-11-06.

One row per month × place of supply (delivery state) × GST rate, with columns: invoices and their taxable value,
credit notes and theirs, net taxable value, net CGST, SGST and IGST, net tax and net value. These are the B2C
small figures for GSTR-1.
- **Dates:** invoices count by invoice date (tax rule 1), credit notes by credit note date (tax rule 2).
- **Values:** `OrderItem::invoicedTotalPaise()` and the credit note lines, so the report always matches the
  printed documents.
- **Intra or inter-state:** `SellerOrder::isInterStateSupply()`.
- **Shared source:** `App\Orders\Exports\Support\GstLines` reads the lines for all three E3c reports.
- **Not split out:** B2C large (an inter-state invoice over ₹1 lakh, which GSTR-1 wants listed one by one). Toy
  orders rarely reach that.

### E3c: HSN summary (`gst_hsn`, owner: Orders). Built 2026-11-06.

GSTR-1 table 12: one row per month × HSN × rate, with net quantity (units invoiced minus units credited), net
taxable value, IGST, CGST, SGST and total.
- **Description:** the first product title seen for that HSN.
- **UQC:** `NOS`, since everything is sold by the piece.
- **Missing HSN:** shown as "Not set".

### E3c: TCS (`tcs`, owner: Orders, not Settlements as first planned). Built 2026-11-06.

One row per month, with columns: taxable supplies, returns (credit notes), net taxable supplies, the intra- and
inter-state split, CGST/SGST TCS (0.25% each) and IGST TCS (0.5%) on that net, TCS due, TCS deducted in the
ledger, the difference, 194-O TDS deducted, and the operator GSTIN.
- **Owner:** Orders owns the invoice figures, so the report lives there and reads the ledger through
  `App\Orders\Contracts\LedgerTaxDeductionLookupInterface`. Settlements' `OrdersLedgerTaxDeductionAdapter`
  implements it, netting TCS and TDS reversals by their `reversal:…:tcs:` / `:tds:` keys.
- **Why a difference can appear:** the ledger deducts when an order's fees are worked out and reverses on
  cancellation or return. That can fall in a different month from the invoice or credit note.
- **Settings:** `exports.operator_gstin` comes from `MARKETPLACE_GSTIN` in `.env` (blank until set).
  `exports.tcs_rate_percent` is 0.5.

## Scheduled

- `exports:prune`, daily: delete expired files, mark them `expired`, fail exports stuck in `running`.

## Tests

- A seller can't see, download or reuse another seller's export (page, download route, and the
  `GenerateExport` job's scope).
- Each report's heading and one row match fixed fixtures, including money as rupees, IST dates, and text for
  pincodes and SKUs.
- The formula injection guard on a title like `=HYPERLINK(...)`.
- Settlements report totals equal the `payments-statement` totals for the same month.
- The ledger running balance carries over between two back-to-back ranges.
- The limits: a 4th concurrent export is refused, an identical request reuses the existing one, and the 366-day
  maximum.
- Prune: an expired file is deleted and its row kept, and a stuck `running` export is failed.
- No buyer name, address, phone or email appears in any report file.
- `ExportsDecouplingTest`.
- Remember to clear `bootstrap/cache/config.php` before running tests.

## Deploy notes

E1 adds a migration, a route, a scheduled command and config. Staging doesn't run anything after a pull, so
`migrate` and `optimize:clear` are needed there after the push. The Reports page uses new Tailwind classes, so
run `npm run build` and commit `public/build`.

## Tax rules for E3 (researched 2026-11-06)

These answer the five questions that used to block E3. They come from public commentary on the CGST Act, CBIC
notifications and the Income-tax Act, not from a CA. The two points marked **CA check** are the ones still worth
a professional's confirmation. The rest are settled law.

1. **Report month = invoice date.** Section 31 says the invoice for goods that move is issued on or before removal,
   and Section 12 makes the invoice date the time of supply. Our invoice is numbered and dated when the shipment
   is created (`SellerOrderFulfillmentService::getOrCreateInvoiceNumber`, called by `ShipmentService`), so the
   invoice date is the dispatch day in IST. GST reports group sales by invoice date, never by delivery date.
2. **Returns need credit notes.** Under Section 34, a return reduces the seller's GST only through a credit note.
   There is no deadline to issue one, but it must be reported by 30 November after the financial year ends (or
   the annual return, if earlier). We issue none today, so **credit notes are a prerequisite for E3** (see E3a
   below). An RTO after dispatch also needs one, because it was already invoiced. **CA check:** confirm the RTO
   treatment.
3. **Coupons.** A **seller-funded** coupon shown on the invoice is a discount under Section 15(3), so the seller's
   taxable value is the discounted price. For a **platform-funded** coupon, consideration can come "from the
   recipient or any other person", so the seller's taxable value is the full price and the platform's share is
   part of what they're paid. A Gujarat advance ruling (Gensol Ventures, 2021) treated an operator-funded discount
   differently, but it binds only that applicant and had the operator taxed as the supplier under Section 9(5).
   **CA check:** confirm the platform-funded treatment, and check whether today's invoices print it this way.
4. **TCS and TDS.**
   - **GST TCS (Section 52):** 0.5% of net taxable supplies (supplies minus returns in the same month) since
     10 July 2024 (Notification 15/2024-CT and 01/2024-IT). That's 0.25% CGST + 0.25% SGST within a state, and
     0.5% IGST between states. We file it in GSTR-8 by the 10th of the next month. The fee schedule's `tcs_rate`
     (0.50) is the total.
   - **Income-tax TDS (Section 194-O):** 0.1% since 1 October 2024, and 5% without a PAN (Section 206AA). This
     matches `tds_standard_rate` 0.10 and `tds_no_pan_rate` 5.00. It's income tax, so it is shown next to TCS but
     kept out of the GST figures.
5. **Sellers without a GSTIN.** Since 1 October 2023 (Notifications 34/2023-CT and 37/2023-CT), an unregistered
   seller may sell through a marketplace only if all of these hold: a PAN and a GST enrolment number from the
   portal, one state only, and no inter-state supplies. The marketplace must not collect TCS from them. If we allow
   such sellers, that needs onboarding (enrolment number), checkout (block other states for their listings) and
   settlement (no TCS) changes before any report. Their report would be a plain sales summary, not GST or TCS.
   Until we decide, E3 assumes every seller has a GSTIN.

### E3 order of work

- **E3a, credit notes (built 2026-11-06):** `App\Orders\Services\CreditNoteService`, tables `credit_notes`,
  `credit_note_items` and `seller_credit_note_sequences`.
  - **Number:** `C{seller}/{FY}/{00001}`, its own series per seller per financial year (invoices are `S…`), at
    most 16 characters.
  - **When:** issued in the same transaction as any customer refund (return, undelivered, lost reship, prepaid
    cancellation; `CustomerRefundService::createRefund`). Also issued when an invoiced seller order becomes
    Cancelled, RTO or Lost (`OrderService::transitionSellerOrderStatus`), for COD orders that get no refund.
  - **Each unit is credited once,** whichever comes first. Nothing is issued before the order is invoiced, or for
    ₹0 replacement lines.
  - **Value:** the units' share of the line total and its GST, with cumulative rounding, so crediting every unit
    gives back exactly the invoice. A refund an admin cut short scales the note down. CGST/SGST split when the
    seller's pickup state is the delivery state, IGST otherwise.
  - **Pages:** see the tax invoice below; credit notes print from the same layout.
- **Tax invoice (built 2026-11-06, with E3a):** printable Rule 46 invoice from `App\Orders\Http\Controllers\TaxDocumentController`
  (`orders.document` layout, `orders.invoice` and `orders.credit-note` views).
  - **Who:** the seller (`seller.orders.invoice`, `seller.orders.credit-notes.show`) and the customer
    (`orders.invoice`, `orders.credit-note`), from links on their order pages. Only once the invoice number exists.
  - **Supplier:** a snapshot (`seller_orders.invoice_supplier`: legal name, GSTIN, address, state) is taken when the
    invoice number is issued, so later profile edits never change a reprint. Older invoices fall back to the
    current profile.
  - **Content:** supplier, bill-to/ship-to name and delivery address (never the phone), state names with GST
    codes (`App\Support\GstStateCodes`), HSN, quantity, taxable value, rate, CGST/SGST or IGST, total, "not
    payable on reverse charge", and "Authorised signatory". **CA check:** whether a digital signature is needed
    (Rule 46(q)).
  - **App order allocation.** Sprynt invoices the delivery, small-cart and handling fees separately from the seller's goods invoice. The seller ledger credits goods proceeds less commission and existing seller fees. The rider receives the entire tip. Export all components in integer paise from the order snapshots.
- **E3b, coupon check (done for documents, 2026-11-06):** `OrderItem::invoicedTotalPaise()` and
  `invoicedGstPaise()` apply tax rule 3. A seller-funded coupon lowers the invoiced value and its GST. A
  platform-funded one doesn't, and the invoice shows it as "Coupon paid by Khilauna" with the amount the customer
  paid. Invoices and credit notes both use these. **Not changed:** `order_items.gst_amount` (still on the full line)
  and the fee and TCS calculations; E3c reports must use the invoiced values.
- **E3c, reports (built 2026-11-06):** `gst_sales`, `gst_hsn` and `tcs`, see the report sections above.
