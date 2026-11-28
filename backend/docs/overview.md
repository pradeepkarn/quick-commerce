# How the code is organised

Khilauna is an online marketplace. Many sellers list products; customers buy from several sellers in one order; the
marketplace collects the money, takes its fees and pays each seller. This page explains how the code is split up so you
know where to look.

## The three websites in one app

One Laravel app serves three kinds of people. Each has its own pages and its own look.

| Who | Address | Pages live in | Signs in as |
|---|---|---|---|
| Customers | `/`, `/products`, `/cart`, `/orders` | `resources/views/pages/storefront/` | a **user** (`users` table) |
| Sellers | `/seller/...` | `resources/views/pages/seller/` | the same **user**, who also has a seller profile |
| Staff | `/admin/...` | `resources/views/pages/admin/` | an **admin** (`admins` table, separate login) |

A seller is not a separate account type. A seller is a normal user with a row in `seller_profiles`. Staff are
completely separate: their own table, login page and permissions.

## What a page is made of

Pages are **Livewire single-file components**: one Blade file holds both the PHP class and the HTML. You can spot them
by the ⚡ in the file name, for example `resources/views/pages/storefront/⚡checkout-summary.blade.php`.

When a customer clicks a button, the page calls a method on its PHP class. That method should stay thin: it checks
who is asking, then calls a **service** that does the real work.

```mermaid
flowchart LR
    A[Browser] --> B[Livewire page<br/>⚡something.blade.php]
    B --> C[Service<br/>app/Module/Services]
    C --> D[(Database<br/>Models)]
    C --> E[Other modules<br/>through contracts]
    C --> F[Outside services<br/>Razorpay, Shiprocket, mail]
```

Example: the **Confirm order** button on checkout calls `confirmOrder()` on the checkout page, which calls
`OrderService::place()` in the Orders module.

## Modules

Most business logic lives in **modules**: one folder per area under `app/`, each with its own service provider,
services, models and tests. A module is like a department: Orders knows about orders, Shipping knows about couriers.

| Module | What it does in one line | Page |
|---|---|---|
| Orders | Turns a checkout into an order and seller orders, tracks their status, cancels and refunds | [Orders](/modules/orders) |
| Payments | How customers pay: cash on delivery or online (Razorpay), refunds back to the card or UPI | [Payments](/modules/payments) |
| Catalog | Read access to products for other modules, vertical lookups, and seller declarations (country of origin, manufacturer) | coming |
| Checkout | The checkout session between the cart and the order | coming |
| Shipping | Couriers (Shiprocket, Ekart): delivery checks, shipments, labels, tracking | coming |
| Fees | Works out the marketplace's commission and charges for each item sold | coming |
| Settlements | What each seller is owed, when it is released and the weekly payouts | coming |
| Returns | Customer returns, undelivered packages, courier claims | coming |
| Coupons | Discount codes and who pays for the discount | coming |
| Sellers | Gives other modules a seller's pickup address and payout bank details | coming |
| Helpdesk | Support tickets between customers, sellers and staff | coming |
| Reviews | Product ratings and reviews | coming |
| Search | Product search and the `/products` filters | coming |
| SEO, Content | Page titles, sitemaps, share images; the home page and content pages built from editable sections | coming |
| Branding, PhoneAuth, Personalisation, CatalogImport | Logo and name; mobile-number login; made-to-order fields; importing a catalogue | coming |

Some shared code sits outside modules, mostly from before modules were introduced:

| Folder | Holds |
|---|---|
| `app/Models` | Core models used everywhere: `User`, `SellerProfile`, `Product`, `ProductVariant`, `Listing`, `Category`, `Brand`, `Cart` |
| `app/Services` | Shared services such as `CartService` and `ProductBuyBoxService` |
| `app/Support` | Small helpers, for example `AdminPermissions` (the list of staff permissions) |
| `app/Http`, `app/Mail`, `app/Policies` | Controllers, emails and access rules not owned by a module |

## How modules depend on each other

An arrow means "uses". Orders is in the middle: most modules either feed it or build on it.

```mermaid
flowchart TB
    Checkout --> Coupons
    Checkout -.-> Orders
    Orders --> Catalog
    Orders --> Coupons
    Orders --> Payments
    Payments --> Orders
    Orders --> Reviews
    Orders --> Helpdesk
    Fees --> Orders
    Settlements --> Fees
    Settlements --> Orders
    Settlements --> Sellers
    Shipping --> Orders
    Shipping --> Sellers
    Returns --> Orders
    Returns --> Shipping
    Returns --> Settlements
    SEO --> Content
    Content --> Catalog
```

(Checkout uses Orders from its page, not from its module code, hence the dotted line.)

## How modules talk to each other

Modules should not reach into each other's insides. They talk in three ways:

1. **Contracts.** A contract is a PHP interface that says "you can ask me these things". The module that owns the
   data implements it; others ask for the interface, never the class. Example: Orders asks Payments
   `PaymentMethodAvailabilityInterface::assertAllowed()` before placing an order. Contracts sit in
   `app/<Module>/Contracts/`, and the module's service provider says which class answers them.
2. **Events.** A module announces something happened and others react. Example: Orders fires `OrderPlaced`; the Fees
   module listens and works out the fees for that order.
3. **Direct calls to a service**, used sparingly where two modules are tightly linked (Payments calls
   `OrderService::confirmPaidOrder()`).

Some of these rules are checked automatically. The tests in `tests/Feature/Architecture/` fail if, for example, the
Orders module uses the Checkout module's classes.

## Where to find things

| You are looking for | Look in |
|---|---|
| A page | `resources/views/pages/` then `storefront`, `seller`, `admin` or `auth`, file `⚡name.blade.php` |
| Which URL opens which page | `routes/web.php`, `routes/seller.php`, `routes/admin.php`, plus `app/<Module>/routes/` |
| Business logic | `app/<Module>/Services/` |
| What one module offers others | `app/<Module>/Contracts/` |
| Database tables | `database/migrations/` (one file per change, in date order) |
| Scheduled jobs (cron) | `routes/console.php` |
| Settings from `.env` | `config/*.php` |
| Tests | `tests/Feature/<Module>/` |

## Money, ids and time

- **Money is always stored in paise** (1 rupee = 100 paise) as whole numbers. `149900` means ₹1,499. Never use decimals
  for money.
- **Orders, seller orders, payments and refunds use ULIDs** as their id: a 26-character text id like
  `01k6p7bq...`. Products, users and most other tables use normal numbers. A column that points at an order must be
  text, not a number.
- **Times are stored in UTC** and shown in India time (`config('app.display_timezone')`, Asia/Kolkata).
