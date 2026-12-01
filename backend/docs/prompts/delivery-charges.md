# App order charges

Sprynt receives the delivery fee, small-cart fee and handling fee. Show each charged amount on the customer's separate Sprynt fee invoice using the amounts recorded at checkout. The rider earns the entire tip. The seller invoices the goods and receives the goods proceeds less commission and existing seller fees. Exclude the three platform charges and rider tip from seller settlements.

## Historical web order rules

The following specification applies only to the retired web order design.

# Delivery charges (buyer pays shipping)

Status: approved 2026-11-24 with the defaults below; **D1 built** (2bd4bcb, branch `delivery-charges-d1`); **D2 built** on branch `delivery-charges-d2`. Switch off by default.

## Why

Today the buyer never pays delivery. `CheckoutIntentService` (line ~260, "Free for now") and
`OrderService::place` (line ~205) both set it to 0, and the seller pays the courier through the fee
schedule's shipping slabs (`FeeCalculator`). That fails in two cases:

1. **Low-price items.** The BTS night lamp sells at ₹165, but the cheapest courier booking is about ₹110.
   Free delivery takes most of the price.
2. **Heavy items in a big order.** "Free above ₹500" would also make a 3 kg item ship free.

## The rule

The charge is **per package** (one seller's parcel, as it is shipped) and is worked out from the
**packed weight** (variant `weight` × qty; the schedule's default weight when it is missing).

| Packed weight in the package | Buyer pays (default, admin can edit) |
|---|---|
| up to 500 g | ₹99 |
| up to 1 kg | ₹129 |
| each further 500 g | +₹40 |

- **Free delivery:** a package whose item value (after coupon) is ₹499 or more ships free **up to 1 kg**.
  Above 1 kg the buyer pays only the extra weight. For example, at 3 kg the extra 2 kg costs 4 × ₹40 = ₹160.
- **Heavy / bulky product types:** this is a tick on the vertical. These items always pay their own weight
  in full and never count towards free delivery.
- **Several sellers** mean several packages, so each package has its own charge and its own free-delivery check.
- Coupons apply to items only and never discount delivery.

All of these numbers are admin settings: the switch, the slab prices, the free-delivery value, and the
free weight.

## Examples (default numbers)

| Cart | Buyer pays for delivery |
|---|---|
| BTS lamp ₹165, about 200 g | ₹99 |
| ₹600 of light toys, 800 g | Free |
| ₹650 including a 3 kg item (3.2 kg in total) | ₹200 (free 1 kg, 5 × ₹40 for the remaining 2.2 kg) |
| ₹165 lamp from seller A + ₹600 from seller B | ₹99 (A) + Free (B) |

## Where the money goes (recommended: Option A, as Flipkart does)

- The delivery charge is part of the **seller's sale** and goes on the seller's tax invoice as its own line,
  "Delivery charges". It is taxed at the **GST rate of the items** it ships with (composite supply). When a
  package mixes rates, the highest rate in it applies. **CA to confirm.**
- Commission is **not** charged on delivery. TCS (and TDS) **does** include it, because it is part of the
  taxable value. **CA to confirm.**
- The seller's shipping-fee deduction stays as it is today, so the buyer's charge pays most of the courier
  cost back to the seller. For the lamp: the seller receives ₹99 more and still pays about ₹110 shipping.

(Option B, where Khilauna keeps the charge as its own service at 18% GST and lowers the seller's fee, needs
Khilauna's own invoice to the buyer. It is not recommended.)

## Refunds

- **Cancelled before shipping:** the delivery charge is refunded with the items. A late-cancel gateway fee
  (cancellation-fee module) is still kept as today.
- **Returned because the seller is at fault** (wrong, damaged or defective item): delivery is refunded.
- **Returned for a change of mind:** delivery is **not** refunded (default; the owner can choose).
- **Partial cancel or return** inside a package: delivery is refunded only when the last item of that
  package goes.

## Where the buyer sees it

- **Product page:** "Delivery ₹99 · free on ₹499+ from this seller". For a heavy item: "Heavy item: delivery
  from ₹X".
- **Cart:** a delivery line per seller, and "Add ₹N more from {seller} for free delivery".
- **Checkout summary, order page, confirmation email, invoice and admin order page:** delivery as its own
  line. The email and admin page already show "Free" when it is 0.

## Build (behind the switch, off until the end)

- **D1 – calculate and charge**
  - Settings page in admin: switch, slabs, threshold, free weight; "heavy" tick on verticals.
  - `DeliveryChargeCalculator` (one place), used by `CheckoutIntentService` and `OrderService::place`, so
    the checkout total and the placed total always match.
  - New `seller_orders.delivery_fee` (paise); `orders.delivery_fee` = the sum.
  - Cart and checkout lines.
  - *As built (D1):* `App\Delivery` (`DeliveryChargeSetting`, `DeliveryChargeCalculator`, `DeliveryLine`,
    `PackageDeliveryCharge`).
    - Packages are keyed exactly as `OrderService::place` splits them (seller, then the A5c pickup key).
    - Weight per unit follows the courier booking: variant weight (up to 20 counts as kg), 500 g when it is
      missing, and the size weight (L × W × H cm ÷ 5 g) when that is more.
    - Settings page: Admin → Delivery Charges (`admin.shipping.delivery-charges`). It needs `shipping.view` to open
      and `shipping.manage` to save, and shows a live table of example packages.
    - Heavy tick: `verticals.is_heavy`.
    - Shown in the cart (with the "Add ₹N more" hint), at checkout, and on the customer's order page.
    - **`seller_orders.grand_total` still holds only the items.** The delivery fee is in `seller_orders.delivery_fee`
      and `orders.grand_total`. COD collection, refunds, the invoice and settlement do not include it yet: that is
      D2, and the reason the switch must stay off until then.
- **D2 – money and papers**
  - Invoice line with GST.
  - Settlement credit to the seller.
  - TCS/GST reports include it.
  - Refund rules above.
  - Product-page line.
  - *As built (D2):*
    - **COD:** the courier collects `SellerOrder::customerTotalPaise()` (items + delivery). On a partial delivery it
      collects the delivered items + delivery. The checkout COD limit check counts delivery.
    - **Tax:** delivery is taxed like the principal item (highest GST rate in the package, its HSN):
      `SellerOrder::deliveryTax()`.
      - Invoice: a "Delivery charges" line.
      - GST/HSN/TCS reports: a line of its own (units 0).
    - **Refunds:** `createRefund(..., withDelivery: true)` adds the delivery charge when the units are the package's
      last ones, once per package (`customer_refunds.delivery_fee_paise`).
      - Used for: customer cancellations of paid packages; returns whose fault is not customer remorse; a failed
        check that is fully refunded with the seller blamed; reverse parcels the courier lost (unless remorse);
        undelivered or lost reship items.
      - Change-of-mind returns and partial-amount refunds keep it.
    - **Credit notes:** a credit note credits delivery in a line with no order item.
      - Added when a refund gives delivery back, and on cancel, RTO or lost (whole package).
      - At most once per package.
    - **Seller payout:** the settlement credits a `delivery_charge` ledger entry, with TCS and TDS on it at the
      fee schedule's rates. No commission or other fees are charged on it.
      - A cancel voids everything as before.
      - RTO reverses it with the sale; the seller still pays forward and RTO shipping.
      - A refund that gives delivery back reverses it in its own settlement (`kind=return`,
        `reference_id=delivery:{refund}`), due at once.
    - **Shown to buyers and sellers:** the product page says "Delivery ₹99 · free on ₹499+ from this seller". The
      seller and admin order pages show delivery and the full amount to collect.
    - **Not automatic:** refunding a **prepaid RTO** to the customer stays manual, as before. If it is refunded,
      add delivery by hand.
- **D3 – switch on** after a live-copy rehearsal and a real staging order.

Tests must never call a courier API. With the switch off, every total stays exactly as today.

## Decisions for the owner

1. Option A (seller's invoice) or Option B.
2. Slab prices: ₹99 / ₹129 / +₹40 per 500 g?
3. Free delivery at ₹499 per seller package, covering up to 1 kg?
4. Is delivery refunded on change-of-mind returns? (Default: no.)
