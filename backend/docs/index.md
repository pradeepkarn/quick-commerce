---
layout: home

hero:
  name: Khilauna Developer Docs
  text: How the marketplace code is built
  tagline: A multi-seller marketplace for India (kids' toys, room decor, gifts). Laravel 13, Livewire single-file components, Flux UI, Pest.
  actions:
    - theme: brand
      text: How the code is organised
      link: /overview
    - theme: alt
      text: Read a module
      link: /modules/orders
    - theme: alt
      text: Handoff notes
      link: /HANDOFF

features:
  - title: One page per module
    details: Purpose, folder map, tables, flows with the real method names, how it talks to other modules, entry points, rules and tests.
  - title: Written from the code
    details: Class and method links open the source on GitHub at the right line. When code and a page disagree, the code wins and the page is fixed.
  - title: Specs and runbooks
    details: The agreed specs behind each feature, and step-by-step runbooks for imports, feeds and sign-in providers.
---

## Before you change code

- Delete `bootstrap/cache/config.php` before any test run. A cached config once made tests wipe the real local database.
- `composer ci:check` is the same check as CI: Pint, PHPStan level 7 (no baseline) and the full test suite. Keep it green.
- Local uses SQLite; staging uses MariaDB. Columns that point at orders, payments or refunds hold ULIDs and must be text.
- Staging (Hostinger) only pulls code. Migrations, `permissions:sync` and `optimize` are run by hand after a push.

## Modules

| Module | What it does |
|---|---|
| [Orders](/modules/orders) | Turns a checkout into an order and one package per seller, and follows each package to delivery, cancellation or refund |
| [Payments](/modules/payments) | Cash on delivery or online payment through Razorpay, refunds back to the card or UPI |
| Catalog, Checkout, Shipping, Fees, Settlements, Returns, … | coming next, see the [overview](/overview) |

New here? Start with [how the code is organised](/overview) and the [words used in these docs](/glossary).
