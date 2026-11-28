# Seller snapshot on orders, and seller detail changes: spec

Agreed 2026-11-08. Two parts on their own branches, each stopped and reported before the next.

## Principle

**An order carries its own copy of the seller's details, taken when the order is placed.** Nothing the seller
changes later (store name, legal name, GSTIN, PAN, business type, email, phone, pickup address) changes an order,
its invoice, credit notes, tax reports, courier booking or order pages. This matches how Flipkart and Amazon keep
records, and Indian GST rules: an issued invoice is never edited.

Two things deliberately use the seller's **current** details, as the big marketplaces do:

| Purpose | Uses | Why |
|---|---|---|
| Contacting the seller about an order (emails, notifications) | current account | an old email may no longer be read |
| Paying out money | current verified bank account | paying into a closed account fails; each payout already records the account it paid |

Bank details are therefore **not** copied into orders.

## Part 1: the snapshot

### What is copied (`seller_orders.seller_snapshot`, JSON, versioned)

```
version            1
seller_profile_id  (the order stays linked to the account by id)
store_name, store_slug, legal_name, business_type
gstin, pan         (pan stays encrypted at rest, like on the profile)
email, phone       (login email; support phone, else the login phone)
pickup             line1, line2, city, state, postal_code, country, fingerprint
taken_at
```

Built in one place (`SellerSnapshot::fromProfile`). New fields go there with a version bump; readers use the value
object, never the JSON shape, so adding fields later (for example several pickup locations) touches one class.

The existing columns `seller_store_name`, `seller_gstin`, `seller_pickup_state` stay, filled from the snapshot, for
search and lists.

### Who reads it

| Reader | Today | After |
|---|---|---|
| Tax invoice, credit notes | invoice-time copy, else the live profile | the snapshot (old invoice-time copies still win for invoices already issued) |
| Courier booking, shipping label, returns to seller | live profile | the snapshot |
| Fees (seller state) | order columns | the snapshot |
| Admin, seller and customer order pages | order columns | the snapshot |

Orders without a snapshot (test orders placed before this) fall back to today's behaviour.

### Courier warehouses per pickup address

Couriers collect from a warehouse registered per seller (`WH-{seller id}`), from the seller's live address. That
cannot honour an old order's address. Registrations become **one per seller, courier and pickup address**
(`seller_shipping_profiles.address_fingerprint`). The first address keeps the alias `WH-{seller id}`; any other
address gets `WH-{seller id}-{fingerprint}`. A booking registers (once) and uses the warehouse for the address on
its order. This also prepares several pickup locations per seller.

### Admin safety valve

**Admin → Orders → (order) → Change pickup address** for one package, only before it has a shipment: the snapshot's
pickup address changes, the reason and old/new address are logged. Invoice details (legal name, GSTIN) are not
touched.

## Part 2: seller detail changes

- Admin switch per seller **"Allow seller to edit business details"** on Admin → Sellers → (seller). It switches off
  by itself after the seller saves, so each change needs a fresh admin OK.
- When on, Store profile unlocks legal name, GSTIN, PAN, business type, bank holder / account (typed twice) / IFSC
  and the pickup address. Email (login) and the store web address are never editable there. Description, logo,
  banner and support contact stay freely editable as today.
- Checks: GSTIN format; the PAN inside the GSTIN equals the PAN; the GSTIN state code matches the pickup state;
  IFSC format.
- A seller with unshipped orders is told those orders still go from the old address.
- A bank change records `bank_updated_at` (existing payout safety) and emails the seller.
- Every change is recorded (`seller_profile_changes`): field, old and new value (PAN and bank masked), who allowed
  it, when. Admin sees the history on the seller's page.
- One account = one GSTIN (Flipkart's rule). A seller with GST in another state opens a second account.

### As built (branch seller-profile-edit)

- `seller_profiles.details_edit_until` (admin picks 1 to 30 days, default 7) and `details_edit_allowed_by`. The unlock
  also runs out by itself, and admin can lock it again early. `SellerProfile::canEditBusinessDetails()`.
- `App\Sellers\Services\SellerBusinessDetailsService`: `allowEditing`, `lockEditing`, `markBankVerified`, `update`.
  Checks live in `App\Sellers\Support\SellerBusinessRules`; the fields in `App\Sellers\Data\SellerBusinessDetails`.
- Store profile has one **Business details** card (locked: read-only, PAN and account masked; unlocked: the form).
  The account number starts blank; blank keeps the current account. Store name, description, logo, banner and support
  contact stay freely editable.
- Bank & payout settings is now read-only and points to Store profile; the old bank form there is gone.
- Any change emails the seller (`SellerBusinessDetailsChangedMail`), listing the fields; a bank change adds that
  payouts wait for a check.
- A bank change still sets `bank_updated_at`. New `bank_verified_at`: someone with sellers.manage and sellers.kyc
  presses **Mark new bank account checked** on the seller page, and payouts resume (`SellerProfile::isBankVerified()`).
- `seller_profile_changes` holds each field change (PAN and account number show only the last 4), who changed it and
  which admin allowed it. Admin sees the last 50 on the seller page; GSTIN values are masked without KYC access.

## Not doing

Several pickup locations per seller (the warehouse change above prepares it), document upload and admin approval of
each change (the admin switch is the approval), bank penny-drop verification.
