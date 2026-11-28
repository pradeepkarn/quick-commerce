---
title: Payments
covers:
  - app/Payments
  - config/payments.php
  - resources/views/pages/storefront/⚡order-pay.blade.php
  - resources/views/pages/admin/⚡payment-settings.blade.php
  - resources/views/pages/admin/⚡payments-index.blade.php
verified: 90aebc1
---

# Payments

## In one minute

The Payments module decides **how a customer can pay** and **takes the money**.

- **Cash on delivery (COD):** the customer pays the courier. Nothing happens at checkout.
- **Online:** the customer pays at checkout with UPI, card, netbanking or a wallet, through Razorpay.

Example: a customer orders a lamp for ₹1,499 and chooses **Pay online**. The order is saved and the lamp is held for
them. They pay in the Razorpay window. Razorpay tells our site the money arrived, and only then does the seller see
the order.

It also sends refunds back to the card or UPI the customer paid with, and checks every morning that our records match
Razorpay's.

**Not in this module:** orders, stock, coupons and the refund records themselves. Those belong to
[Orders](/modules/orders). Payments asks Orders to change an order when money arrives or does not.

The full plan behind it is in the [payments spec](/prompts/payments).

## Where the code is

```
app/Payments/
├── PaymentsServiceProvider.php   sets the module up: contracts, routes, commands
├── routes/payments.php           the webhook address and the "back from Razorpay" address
├── Contracts/                    what other modules may ask this module
├── Gateways/                     one class per way of paying (COD, Razorpay)
├── Services/                     the real work
├── Models/                       database tables
├── Enums/                        fixed lists of values (statuses, test/live)
├── DTOs/                         small objects that carry data around
├── Http/Controllers/             receive Razorpay's webhook and the customer's return
└── Console/                      three jobs that run on a timer
config/payments.php               which gateway classes exist, and their keys from .env
```

| Class | What it does |
|---|---|
| [`PaymentSettingsService`](../../app/Payments/Services/PaymentSettingsService.php) | Reads and saves the admin settings, and says which ways to pay checkout may show |
| [`OnlinePaymentService`](../../app/Payments/Services/OnlinePaymentService.php) | Starts an online payment, handles Razorpay's answers, confirms the order once, cancels unpaid orders |
| [`GatewayRefundService`](../../app/Payments/Services/GatewayRefundService.php) | Sends a refund back to the card or UPI the customer paid with |
| [`PaymentReconciliationService`](../../app/Payments/Services/PaymentReconciliationService.php) | The daily check: compares our payments with Razorpay's list |
| [`PaymentGatewayManager`](../../app/Payments/Services/PaymentGatewayManager.php) | Finds the right gateway class from its short name (`cod`, `razorpay`) |
| [`RazorpayGateway`](../../app/Payments/Gateways/RazorpayGateway.php) | Talks to Razorpay's API |
| [`CashOnDeliveryGateway`](../../app/Payments/Gateways/CashOnDeliveryGateway.php) | Stands for COD, so COD and online are handled the same way |

## Data

| Table | One row for | Important columns |
|---|---|---|
| `payment_settings` | the whole site (only one row) | COD on/off, COD limit, online on/off, which gateway, test or live, minutes before an unpaid order is cancelled |
| `payments` | each try to pay online | which order, Razorpay's order and payment ids, amount, status, `flag` (something admin must check) |
| `payment_webhooks` | each message Razorpay sends | Razorpay's event id (so the same message is never handled twice), the message itself |
| `payment_reconciliations` | each day checked | how many payments matched, and the problems found |

Money is in **paise** (`149900` is ₹1,499). Payment and order ids are **ULIDs** (text). See the
[glossary](/glossary).

### Status of a payment try

| Status | Means | Next |
|---|---|---|
| `created` | Razorpay is ready for the customer to pay | paid, failed or expired |
| `authorized` | the bank approved it, money not taken yet | we capture it straight away |
| `captured` | the money is taken | final |
| `failed` | the payment did not go through | the customer can try again |
| `expired` | the order was cancelled because it was not paid in time | final |

A **flag** marks a payment admin must look at: paid after the order was cancelled, paid twice, wrong amount, a refund
that failed, or one Razorpay did not list. Admin marks it resolved on the Payments page.

### What the order looks like meanwhile

| Order status | When | Can the seller see it? |
|---|---|---|
| Awaiting payment | Online order created, not paid yet. The items are held. | No |
| Placed | Paid (or a COD order) | Yes |
| Cancelled | Not paid in time. Items and coupon are released. | No, and no emails are sent |

## How it works

### Which ways to pay checkout shows

1. `PaymentSettingsService::options()` looks at the admin settings and the order total:
   - **Pay online** if online payment is on and Razorpay's keys are set;
   - **Cash on Delivery** if COD is on, marked unavailable above the COD limit.
2. The checkout page also asks the courier: if it can't collect cash at that pincode, COD is unavailable; if it can't
   deliver there at all, **no** way to pay is offered.
3. When the order is placed, `OrderService::place()` checks the chosen method again on the server, so nobody can pick
   a method that is switched off.

### An online payment, start to finish

```mermaid
sequenceDiagram
    participant C as Customer
    participant S as Our site
    participant R as Razorpay

    C->>S: Presses "Continue to payment"
    S->>S: Saves the order as "awaiting payment", holds the items
    C->>S: Opens the pay page, presses "Pay"
    S->>R: Creates a Razorpay order for the order total
    S-->>C: Opens the Razorpay window
    C->>R: Pays
    R-->>C: Payment id and a signature
    C->>S: Comes back to our site
    S->>S: Checks the signature, asks Razorpay for the payment
    R->>S: Webhook "payment captured" (can arrive first, or alone)
    S->>S: Confirms the order, only once
    S-->>C: "Order placed"
```

In code:

1. **Start.** `OnlinePaymentService::start()` creates a Razorpay order for the order's total and a row in `payments`.
   If the customer tries again, the same Razorpay order is reused.
2. **Back from Razorpay.** `handleReturn()` checks Razorpay's signature (proof the message is real), then asks Razorpay
   for the payment instead of trusting the browser.
3. **Webhook.** `handleWebhook()` checks the webhook's signature, saves the message once, and passes it on.
4. **Decide.** `process()` is the only place that changes a payment:
   - approved but not taken → takes the money (capture);
   - failed → saves the reason; the customer can try again;
   - money taken → confirms the order. If the amount is wrong, the order was already cancelled, or this is a second
     payment, it refunds the money instead and flags it for admin.
5. **Confirm.** `OrderService::confirmPaidOrder()` turns the order into a normal placed order. Sellers now see it,
   emails go out, fees are worked out and the cart is emptied. It runs only once even if the webhook and the customer
   arrive together.

### Orders that are never paid

Every 5 minutes, `payments:expire-unpaid` looks for orders past their time limit (30 minutes by default). Before
cancelling, it asks Razorpay whether a payment came in that we missed. If not,
`OrderService::expireUnpaidOrder()` cancels the order, puts the items back in stock and releases the coupon, without
emailing the seller (they never saw it). The pay page does the same check when the customer opens it, so this still
works if the timer stops.

### Refunds to the card or UPI

1. Any refund on an online order (a return, a cancelled package, an undelivered item) is created by
   `CustomerRefundService::createRefund()` in the Orders module.
2. It waits until everything around the refund is saved in the database, then sends it to Razorpay through
   `GatewayRefundService::refundToOriginalMethod()`. Waiting matters: if the database change failed after money was
   sent, we would have refunded with no record.
3. What happens next:

| Razorpay says | Refund shows |
|---|---|
| done at once | Refunded |
| working on it | Refund in progress, until Razorpay's `refund.processed` webhook (or the hourly check) |
| refused | Refund pending: paid by hand to the customer's UPI or bank, like a COD refund |
| failed later | Refund failed: the customer is asked for UPI or bank details |

### The daily check

At 06:30 India time, `payments:reconcile` compares yesterday's payments with Razorpay's list:

- paid at Razorpay but missing here → applied to the order now;
- paid at Razorpay but not one of our orders → listed for admin (it may belong to another site on the same account);
- paid here but not at Razorpay → flagged for admin.

The result shows on **Admin → Payments**.

## Works with

| Module | How | Why |
|---|---|---|
| Orders asks Payments | contract `PaymentMethodAvailabilityInterface` | is this way to pay allowed for this total? |
| Orders asks Payments | contract `GatewayRefundInterface` | send this refund back to the card or UPI |
| Payments asks Orders | `OrderService::confirmPaidOrder()` and `expireUnpaidOrder()` | change the order when money arrives or doesn't |
| Payments asks Orders | contract `CustomerRefundServiceInterface` | Razorpay's refund news updates the refund |
| Fees | collection fee per payment method in Fee Schedules | the gateway's charge, passed to sellers or not |
| Shipping | "is this cash on delivery?" | online orders ship as prepaid |

## Entry points

| What | Where | Who can use it |
|---|---|---|
| Pay page | `/orders/{number}/pay` | the customer who owns the order |
| Back from Razorpay | `POST /orders/{number}/payment-return` | the customer who owns the order |
| Razorpay webhook | `POST /webhooks/payments/razorpay` | Razorpay (checked by signature) |
| Payment Settings | `/admin/payments/settings` | staff with `payments.manage` |
| Payments list | `/admin/payments` | staff with `payments.view` (buttons need `payments.manage`) |
| `payments:expire-unpaid` | every 5 minutes | the scheduler |
| `payments:sync-refunds` | every hour | the scheduler |
| `payments:reconcile` | every day at 06:30 | the scheduler |

## Settings

| Setting | Where | Changed by |
|---|---|---|
| Razorpay keys and webhook secret | `.env` only: `RAZORPAY_TEST_KEY_ID`, `RAZORPAY_TEST_KEY_SECRET`, `RAZORPAY_LIVE_KEY_ID`, `RAZORPAY_LIVE_KEY_SECRET`, `RAZORPAY_WEBHOOK_SECRET` | the server owner |
| COD on/off and limit, online on/off, test or live, minutes to pay | Admin → Payment Settings | staff |
| Gateway charge passed to sellers | Admin → Fee Schedules → Payment Collection Fees | staff |
| Which gateway classes exist | `config/payments.php` | developers |

Live mode can only be chosen on the live site. After changing `.env` on Hostinger, run `php artisan optimize`.

## Watch out

- **Never call Razorpay while a database change is still open.** If the change is undone, money has moved with no
  record. Refunds wait for the database for this reason.
- **The amount always comes from the order**, never from the browser or a webhook.
- **Only `process()` and `confirmPaidOrder()` may confirm an order.** The customer's return and the webhook can arrive
  at the same moment; both lock the rows so it happens once.
- **Adding a new way to pay:** PHPStan lists every place that must decide what to do with it (refunds, shipping, COD
  amount, order status). Decide each one; don't add a catch-all.
- **Ids pointing at payments or orders must be text columns.** Local tests use SQLite and won't notice; staging
  (MariaDB) fails.

## Tests

| File | Covers |
|---|---|
| [`tests/Feature/Payments/PaymentSettingsTest.php`](../../tests/Feature/Payments/PaymentSettingsTest.php) | the settings page, the COD limit at checkout and when placing an order |
| [`tests/Feature/Payments/RazorpayPaymentTest.php`](../../tests/Feature/Payments/RazorpayPaymentTest.php) | the whole online flow, webhooks, unpaid orders, refunds, the admin list, the daily check |
| [`tests/Feature/Shipping/CheckoutDeliveryCheckTest.php`](../../tests/Feature/Shipping/CheckoutDeliveryCheckTest.php) | no delivery blocks every way to pay; no COD keeps online |

Razorpay is never called in tests: `Http::fake()` pretends to be it. Run after a change (delete
`bootstrap/cache/config.php` first):

```bash
php artisan test --compact tests/Feature/Payments
```

## How to change it: add another gateway (e.g. PhonePe)

1. Create `app/Payments/Gateways/PhonePeGateway.php` that implements
   [`OnlinePaymentGatewayInterface`](../../app/Payments/Contracts/OnlinePaymentGatewayInterface.php): create an
   order, checkout options, check the return, fetch a payment, capture, refund, list payments, fetch a refund, read a
   webhook.
2. Add it to `config/payments.php` under `drivers`, and its keys under `gateways`, read from `.env`.
3. It appears in **Admin → Payment Settings** by itself. Its webhook address is `/webhooks/payments/phonepe`.
4. If its payment window is not a pop-up like Razorpay's, change the script on the pay page.
5. Copy `RazorpayPaymentTest.php` and fake the new gateway's API.

Checkout, orders, refunds and shipping need no change: they only know "online".
