# Developer docs spec

Docs that let any developer understand how each part of the code is built and how it works, written so that someone
new to the project (or new to Laravel) can follow them. Shown as a website (VitePress) built from Markdown in `docs/`.

Branch: `docs-modules`.

## Who reads them

- A developer joining the project who knows PHP but not this codebase.
- The owner, to understand what a part of the shop does without reading code.
- Claude or another agent picking up work.

## Plain-language rules

1. **Short sentences.** One idea per sentence. Under about 20 words where possible.
2. **Say what it is before how it works.** Start every page and section with one sentence a non-developer understands.
3. **Explain a term the first time it appears**, or link it to the [glossary](../glossary.md). Words like ULID,
   webhook, contract, service provider, Livewire component, seller order.
4. **Use real examples.** "A customer buys 2 lamps from Origin Items and 1 puzzle from Giftkidukan: that is one order
   with two seller orders."
5. **Active voice, present tense.** "The service saves the payment", not "the payment is saved by the service".
6. **Tables for lists of things, numbered steps for flows, a diagram when a flow branches.**
7. **Name the real class and method** so a developer can jump to the code, but explain in words what it does.
8. **No filler.** No "this document describes", no marketing words.

## Where pages live

| Page | File |
|---|---|
| Home | `docs/index.md` |
| How the code is organised | `docs/overview.md` |
| Words used in these docs | `docs/glossary.md` |
| How to keep docs up to date | `docs/keeping-docs-updated.md` |
| One page per module | `docs/modules/<module>.md` |
| Specs (already there) | `docs/prompts/*.md` |
| Runbooks (already there) | `docs/*.md`, `docs/imports/*.md` |

## Module page template

Front matter, then the same sections in the same order on every page:

```yaml
---
title: Payments
covers:              # code folders and files this page explains
  - app/Payments
  - config/payments.php
verified: 90aebc1    # the commit the page was last checked against
---
```

1. **In one minute**: what the module does, in plain words, with an example. What it does not do.
2. **Where the code is**: folder tree and a table of the main classes, one line each.
3. **Data**: tables and important columns, statuses and what changes them.
4. **How it works**: the main flows as numbered steps, naming the methods; a diagram where useful.
5. **Works with**: which modules it uses and which use it, and how (contract, event, direct call).
6. **Entry points**: pages, routes, webhooks, commands, scheduled jobs, permissions.
7. **Settings**: config, `.env`, admin settings.
8. **Watch out**: rules that break things if ignored.
9. **Tests**: where they are, what they cover, the command to run.
10. **How to change it**: the common change, step by step.

## Keeping docs up to date

Docs that drift are worse than none. So:

1. **Docs live next to the code** in the same repository. A change that alters how a module works updates its page
   **in the same commit**.
2. **Every module page lists the code it covers** (`covers`) and **the commit it was checked against** (`verified`).
3. **`npm run docs:stale`** lists every module page whose covered code has changed since its `verified` commit,
   with the commits. Run it before a release or when picking up work; fix the page, then set `verified` to the
   current commit.
4. **No line numbers in links.** Links go to files; the text names the method. Line numbers change on every edit;
   method names rarely do.
5. **Stable structure.** The same sections on every page, so an update is "change the row/step that changed".
6. **"Edit this page" link** on the website opens the Markdown file on GitHub.
7. The handoff notes (`docs/HANDOFF.md`) say: update the module page when you change a module.

## Module order

From the dependency map (who imports whom):

| # | Page | Covers | Depends on |
|---|---|---|---|
| 1 | Overview, glossary, keeping docs updated | whole app | |
| 2 | Payments (pilot) | `app/Payments` | Orders |
| 3 | Orders | `app/Orders` | Catalog, Coupons, Payments, Personalisation, Reviews, Helpdesk |
| 4 | Catalog (products, variants, listings, buy box, declarations) | `app/Catalog`, catalog models in `app/Models` | |
| 5 | Checkout and cart | `app/Checkout`, cart service | Coupons, Orders |
| 6 | Shipping | `app/Shipping` | Orders, Sellers |
| 7 | Fees | `app/Fees` | Orders |
| 8 | Settlements and payouts | `app/Settlements` | Fees, Orders, Sellers |
| 9 | Returns and refunds | `app/Returns` | Orders, Settlements, Shipping |
| 10 | Coupons | `app/Coupons` | |
| 11 | Sellers | `app/Sellers` | |
| 12 | Helpdesk (support) | `app/Helpdesk` | |
| 13 | Reviews | `app/Reviews` | |
| 14 | Search | `app/Search` | |
| 15 | SEO and Content (CMS pages) | `app/SEO`, `app/Content` | Catalog, Reviews |
| 16 | Smaller modules: Branding, PhoneAuth, Personalisation, CatalogImport | | |
| 17 | Admin panel and permissions | `routes/admin.php`, `app/Support/AdminPermissions.php` | |

Done in chunks of one or two pages; each chunk is reviewed before the next.

## Not in this spec

- Publishing the website (a password-protected `docs.khilauna.com` is the likely choice, decided later).
- API reference generated from code comments.
