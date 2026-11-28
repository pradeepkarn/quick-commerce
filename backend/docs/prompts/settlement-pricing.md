# Settlement pricing (Flipkart-style)

Status: F1, F2, F3 live, plus flat seller shipping and the one-invoice change (2026-11-24).
`PRICING_SETTLEMENT_ENABLED` is on; `PRICING_SETTLEMENT_LIVE` is off.

Left before go-live:
- Sellers re-price cheap items.
- Boxes for the last listings.
- `pricing:backfill-settlements --apply` (owner's go).
- A test order.

## The idea in one line

The seller says how much money they want in the bank. Khilauna adds its fees and its flat shipping fee, and shows
that total as the price, with free delivery. The customer gets **one invoice**, the seller's, for the whole price.

This is how Flipkart works today. The owner's own Flipkart account shows it:
- Listing → "Settlement to Price Calculator": bank settlement ₹553 + fees and taxes ₹15 + customer logistics fee
  ₹128 = listing price ₹695.
- Each order settles as: customer paid − logistics fee (Flipkart keeps) = seller price − fixed fee − GST/TCS/TDS =
  bank settlement.
- A parcel the courier brings back costs the seller nothing.

## For the seller

| | Example |
|---|---|
| You get in your bank (you type this) | ₹450 |
| + Khilauna fees | commission, closing and collection fees from the Fee Schedule |
| + Shipping fee | Khilauna's flat rate for your box (₹90 up to 2 kg, +₹35 per kg) |
| + Taxes | GST on those fees (claimable), TCS, TDS |
| = **Price the customer sees, free delivery** | the seller's invoice, one invoice |

- **Box size and weight are needed** on every product, because the shipping fee comes from them.
- **The seller pays Khilauna's flat shipping fee and never sees courier costs.** The owner picks the courier; any
  difference is Khilauna's.
- They can also go the other way: type the customer price and see what they get.

## For artisans

- A "Check shipping cost" page in Hindi/English: type the box and see what sending it costs, with a tip when a
  thinner box would cost less.
- Artisans already work "I want ₹X", so nothing new to learn.

## For customers

- Every product shows "Free delivery". There's no delivery line.
- The delivery-charge feature (docs/prompts/delivery-charges.md) stays **switched off**, so customers are never
  charged twice.

## Rules

1. **Shipping = Khilauna's flat rate** (owner, 2026-11-24). It comes from the Fee Schedule's shipping slabs, the same
   in every zone, by charged weight: live ₹90 up to 2 kg, +₹35 per kg, before GST (Ekart's Flat card, which costs
   Khilauna ₹106.20 with GST).
   - **Before and after go-live alike:** sellers pay it as their shipping fee, with 18% GST on fees, which they can
     claim back. Under settlement pricing it's one of the costs the customer price covers. The 18% (SAC 996812) was
     confirmed by the owner and CA on 2026-11-24.
   - **Which courier ships, and what it costs, is internal.** The owner picks the courier in Admin → Shipments, and
     sellers and artisans only ever see Khilauna's rate. Courier costs per destination show only in the admin preview
     (`settlement-calculator` mode `admin`) and Shipping Settings.
   - The seller's fee uses **charged weight**: the variant's weight or its box size (L × W × H ÷ 5000), whichever is
     more (`OrderItemsFeeLookupService`).
   - This replaced the first idea of "average courier cost + 10%", which lost money on COD orders.
2. **Charged weight** = the bigger of the real weight and the size weight (L × W × H ÷ 5000), as couriers bill.
3. **Fees** come from the current Fee Schedule on the whole price, the flat shipping fee included. The calculator
   uses cash on delivery or online, whichever leaves the seller less, so "you get" is never less than shown.
4. **One invoice** (owner, 2026-11-24): the customer gets the seller's tax invoice for the whole price. Khilauna does
   not invoice customers for shipping; it earns from the seller's shipping fee, at 18% GST on fees.
5. **When fees or courier prices change,** the customer price updates by itself and the seller's "you get" stays the
   same. Each change is logged on the listing (F2).
6. **Existing products keep the price the customer sees today.** "You get" is worked out for each (F2). Nobody's price
   jumps.

## Couriers, now and later

- The estimate compares every courier in `config('shipping.rate_sources')`. Each source is a class implementing
  `App\Shipping\Contracts\ShippingRateSourceInterface`.
- Ekart is the first (`EkartRateSource`, from the plans in `shipping.ekart_accounts`).
- A new courier, or a same-day or quick partner (Shadowfax, Porter…), is one more class in that list. No other code
  changes.
- Each source says its service:
  - **standard:** built into prices;
  - **same-day:** a paid extra the customer picks, and it answers only for "same city". It's never built into
    prices.
- Sources never call the courier: the estimate runs as people type. Exact prices from a courier's own rate API (e.g.
  Ekart `/data/pricing/estimate`) can be added later behind a "check exact price" button.

## Build

- **F1 – the calculator, numbers only (built):**
  - `App\Shipping\Services\BoxShippingEstimator`, plus the rate sources: box → cost per destination, minimum to
    maximum, average.
  - `App\Pricing\SettlementPriceCalculator`: "you get" ↔ customer price (`forSettlement`, `forCustomerPrice`).
    `FeeCalculator::quoteWithoutShipping` gives the fees with no seller shipping fee.
  - Shared component `<livewire:settlement-calculator mode="seller|maker">`.
    - Admin → Fee Schedules → "Try settlement pricing" (`admin.fees.settlement-preview`).
    - The seller Fee Calculator page, only when `PRICING_SETTLEMENT_ENABLED` is on.
    - The artisan "Check shipping cost" page (`maker.shipping-check`), live, because it only shows shipping.
- **F2 – products:**
  - Box size and weight required.
  - Listings store "you get"; the customer price is worked out and kept up to date.
  - Existing listings converted keeping today's customer price.
  - Price-change log.
  - *As built (F2, branch `settlement-pricing-f2`):*
    - **Two switches.** `PRICING_SETTLEMENT_ENABLED` shows sellers the calculator, Packing and "you get".
      `PRICING_SETTLEMENT_LIVE` (F4) makes it real. While not live, the calculator says "Preview: starts soon;
      payouts follow today's Fee Schedule", and the edit page says "(from launch)".
    - **Packing card** on the seller edit page: packed weight (g) and L×W×H (cm) per variant.
      - Only the product's creator can save it; it's saved straight onto the variant with no QC, because it's
        courier data. Other sellers see it read-only.
      - While enabled, an active offer can't be saved without it.
      - The add-product wizard has no box fields yet: new products get their box on the edit page after QC.
    - **Each price row** shows "You get ₹X (incl. ₹Y shipping)", plus an "I want ₹" box with **Set price**, which
      fills the selling price.
    - **On save,** `listings.settlement_paise` remembers what the seller gets at the saved price, and every price
      change goes into `listing_price_changes` (source seller or system).
    - **Commands:**
      - `pricing:backfill-settlements [--apply]`: remembers "you get" at today's price for existing listings. It
        never changes a price, and reports the listings with no box.
      - `pricing:refresh-prices`: runs daily at 04:30 and does nothing until live. When live, it moves each price to
        keep "you get", never above the MRP (those are reported instead), and logs it.
    - `App\Pricing\ListingPricer` holds the box, quote, price for "you get", remember and refresh.
- **F3 – orders and payouts:**
  - Each order splits into shipping (Khilauna's, on Khilauna's invoice to the customer) and the seller's sale.
  - The seller pays no shipping fee.
  - Settlements show the 5 lines.
  - RTO costs the seller nothing.
  - *As built (F3a, branch `settlement-pricing-f3`):* everything below happens only while `PRICING_SETTLEMENT_LIVE` is
    on. Off, orders work exactly as before.
    - **Listing:** `listings.price_shipping_paise` holds the shipping built into the current price. It's set on
      seller save, refresh and backfill.
    - **At order time:** `order_items.unit_logistics_paise` = that shipping (at most the unit price). The item's GST
      and the seller's invoice cover only `line_total − unit_logistics × qty` (`OrderItem::sellerLineTotalPaise()`,
      `invoicedTotalPaise()`).
    - **Fees** (`App\Fees\Support\PackageFees`): such items are charged on the seller's part, with no seller
      shipping fee. Items without built-in shipping share the package shipping fee as before.
      - So the settlement's sale and TCS use the seller's part.
      - RTO and return shipping charges, worked out from the seller's shipping fee, are ₹0 for them: a courier
        return costs the seller nothing.
    - **Customer refunds** give back the whole price, shipping included. The seller's credit note covers only their
      part. Khilauna's part is F3b.
    - **Delivery charge** (docs/prompts/delivery-charges.md) is forced off while live. The product page says
      "Free delivery".
  - **Replaced by one invoice (owner, 2026-11-24):**
    - The F3a split is no longer used: orders never set `unit_logistics_paise`, which stays 0. The column and the
      `OrderItem` helpers remain for old data.
    - The seller invoices the whole price and pays the flat shipping fee with the other fees.
    - So F3b (a Khilauna shipping invoice) is not needed.
    - Customer refunds and the seller's credit notes cover the whole price.
    - Live, settlement pricing only changes how prices are set: from "you get", with free delivery shown.
- **F4 – switch on:** after the CA's answer, a live-copy rehearsal and a test order.

Tests never call a courier API.
