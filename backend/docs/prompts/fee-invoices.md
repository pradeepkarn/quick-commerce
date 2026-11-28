# Fee invoices (Khilauna → seller)

Status: built 2026-11-24 on branch `fee-invoices` (owner asked). The CA should confirm the SAC codes.

## Why

Every order charges the seller Khilauna's fees: commission, closing fee, payment collection fee and the flat shipping
fee, plus 18% GST on them. For the seller to claim that GST back, and for Khilauna to report it in GSTR-1, Khilauna
issues the seller a GST tax invoice. Flipkart and Amazon do the same, once a month.

## What it does

- **One invoice per seller per month**, issued on the 1st for the month before (`settlements:fee-invoices --apply`,
  scheduled 03:15 IST).
- Without `--apply` it only reports. `--month=YYYY-MM` picks another month. Running it again issues nothing twice.
- **The amounts come from the seller's ledger**, exactly as the fees were taken from payouts:
  - commission, closing, collection and shipping fees (shipping includes RTO, return and reship charges);
  - less any of them reversed in the same month (cancellations, returns to origin, returns).
- **Lines:** one per fee type with its SAC:
  - commission, closing and collection: 998599;
  - shipping: 996812.

  GST is 18% on each line (`settlements.fee_invoice.gst_rate`).
- **The GST actually deducted** is kept beside the invoice (`ledger_gst_paise`) for reconciling. It can differ by
  paise from the invoice, because deductions are rounded per item.
- **Tax split:** the supplier is Khilauna (ORIGINITEMS, GSTIN 06DBDPK9901F1ZR, Faridabad, Haryana:
  `settlements.fee_invoice.supplier`, overridable in `.env`). The recipient is the seller: legal name, GSTIN and
  pickup address. A seller in Haryana gets CGST + SGST; anyone else gets IGST.
- **Numbering:** Khilauna's own series per financial year, `KF/2627/00001`, apart from seller invoices.
  - Invoice date: the last day of the month.
- **No invoice** when reversals outweigh the fees for the month. The command reports it as `net_credit`; a credit note
  for that case is a later step if it happens.

## Where it shows

- **Seller → Payments:** "Khilauna fee invoices", with a **View / print** link for each invoice. A seller sees only
  their own.
- **Admin → Settlements:** "Fee invoices to sellers", listing every invoice with a month filter and a print view
  (`settlements.view`).

## Also fixed with it

**TDS (Section 194-O)** is now 0.1% of the value **without GST**, as Flipkart deducts it. It used to be taken on the
price including GST. This applies to item fees (`FeeCalculator`) and to the delivery charge credit.

## Code

- `App\Settlements\Services\FeeInvoiceService`, `SellerFeeInvoice`, `FeeInvoiceSequence`,
  `IssueFeeInvoicesCommand`.
- `App\Sellers\Contracts\SellerTaxDetailsLookupInterface`: the seller's legal name, GSTIN and address, since
  Settlements may not read SellerProfile.
- `App\Http\Controllers\FeeInvoiceController`, `resources/views/settlements/fee-invoice.blade.php`, the admin page
  `fee-invoices`.
