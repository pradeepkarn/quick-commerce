# Khilauna: handoff for the next agent

Written 2026-11-05 at the end of a long session. Read this first, then the spec for whatever you pick up.
Master is at `61f07cf`, pushed to github.com/pradeepkarn/shop. The working tree was clean when this was written.

## The project

Khilauna is a multi-seller marketplace for India, focused on kids' toys, kids' room decor and gifts. The owner is
starting with sellers first (target 10 to 15 sellers, 300+ products), then buyers.

- **Stack:** Laravel 13, Livewire single-file components (`resources/views/**/⚡*.blade.php`), Flux UI, Fortify, Pest.
- **Local:** `D:\xampp\htdocs\khilauna.com\shop`, SQLite, served at `http://khilauna.test`. Windows, Git Bash and PowerShell.
- **Staging:** staging.khilauna.com on Hostinger shared hosting, MariaDB, no Node, PHP at `/opt/alt/php83/usr/bin/php`.
- **Not live yet:** khilauna.com itself has not launched.
- **Domains:** khilauna.com and originitems.com are the owner's. giftkidukan.com is NOT; Giftkidukan is a seller and brand on the marketplace.

## How the owner likes to work

- Commit or push only when they say so. Their usual flow is "Commit it", then "Merge and push".
- Work one chunk at a time on a fresh branch from master, stop and report, then wait.
- Agree a spec before big features. Specs live in `docs/prompts/`.
- They just push; Hostinger pulls on its own. Don't add server checklists to answers unless they ask, or a change
  cannot work without one, and then in one line. CI runs on its own too.
- Staging pulls code only. Nothing runs after the pull, so migrations and `optimize` are done by hand.
  When they ask, give `php artisan migrate --force` and `php artisan optimize`, using the PHP path above.
- Keep answers plain and short. Tables work well.
- Be honest about what was and wasn't checked in a real browser.

## Rules that will hurt you if you skip them

1. **Delete `bootstrap/cache/config.php` before any test run.** A cached config made tests wipe the real local database on 2026-11-01.
2. **Never run `catalog-import:run --apply` without the owner's go.** A dry run is fine.
3. **Local data is the owner's real catalogue.** Don't run demo seeders against it. Remove anything temporary you add and confirm it's gone.
4. **Keep PHPStan at 0 errors with no baseline.** Level 7. Don't suppress errors. The only ignores are `trait.unused` for traits used only by single-file components (`phpstan.neon`).
5. **`composer ci:check`** is the same as CI: config:clear, Pint, PHPStan, tests. Keep it green. 1241 tests pass at `61f07cf`.
6. **MariaDB differs from SQLite.** Index names are limited to 64 characters. Test anything MariaDB-specific on a throwaway mysqld on port 3307, never XAMPP's own data, which is corrupt.
7. **`public/build` is committed**, because the server has no Node. Run `npm run build` and commit when CSS or JS changes.
8. **Any new code that emails customers must handle a null email.** Customers can sign up by phone.
9. **Anything setting `products.personalisation` must go through `PersonalisationRules`.** No seller may ask customers for ID, bank, OTP or contact details.
10. **When you change how a module works, update its page in `docs/modules/` in the same commit.** `npm run docs:stale` lists pages whose code changed since they were checked; `npm run docs:dev` shows the docs site. See `docs/keeping-docs-updated.md`.

## Traps

- In Blade, an inline `@php(...)` placed before a block `@php ... @endphp` swallows the code between them. `⚡product-show.blade.php` has inline ones, so don't add a block after them.
- A Blade directive straight after a word (`text@if`) isn't compiled.
- `Http::fake()` called twice doesn't override the first stub.
- In the browser pane, a running background pane stalls CSS transitions, so screenshots of sheets can show half-animated frames. `offsetParent` is null for fixed elements, so don't use it to test visibility.
- `/products` has duplicate checkboxes for desktop and mobile. Scope selectors to the sheet.
- UPIDs differ between installs. Take staging product links from `/feeds/google-shopping.xml`, not from local.
- On this Windows machine, editors briefly lock files, so a scripted write can fail with Errno 22. Retry it.

## Done

| Area | Where |
|---|---|
| Returns phases A and B | merged |
| Support phases 1 to 3 (`App\Helpdesk`, anonymous relay, grievance officer) | `docs/prompts/support.md` |
| Search S1 (database engine) | `docs/prompts/search.md` |
| SEO, admin-editable SEO, CMS page SEO | `docs/prompts/seo-admin.md` |
| Phone OTP (off by default) and Google sign-in (hidden until keys are set) | `docs/sms-otp.md`, `docs/google-login.md` |
| Catalog import, catalogue cleanup, 53 lamps held back | `docs/imports/originitems.md` |
| Google Shopping feed | `docs/google-shopping.md` |
| Personalised products and their rules | `docs/personalisation-rules.md` |
| Product declarations D1 to D4 | `docs/prompts/product-declarations.md` |

## Not confirmed

- **Staging migrations:** the owner was given the commands, but hasn't confirmed running them after `61f07cf`. Until then, `/products` fails without `2026_11_04_000000_create_seller_product_declarations`, and orders fail without `2026_11_05_000000_add_declaration_to_order_items`. Ask first.
- **Seller forms in a real browser:** the "Made to order" box and the "Declarations" form have only been covered by tests. There is no seller login on local data. The owner can try them on staging. A personalisation field called "Mobile number" should be refused.
- **Admin screens in a real browser:** QC "Seller Declarations", "Made to order", "Declared when ordered" and the category BIS switch are covered by tests only.

## Waiting on the owner

1. Get declarations from Giftkidukan (60 products) and Origin Items (11). All 71 live products are undeclared. Only the sellers can honestly declare them, so don't invent values.
2. Set `CATALOG_DECLARATIONS_REQUIRED_FROM`. Blank means undeclared listings keep selling.
3. Switch on "BIS licence required" for Learning Toy, Musical Toy, Action Figure, Baby Rattle, Role Play Toy, Vehicle Pull Along and Stacking Toy (11 live products).
4. CA answers for every **[CA]** item in the declarations spec, including the unit sale price format and whether "sortable" means sorting the products.
5. Share the seller review page for the 53 hidden lamps: https://claude.ai/artifact/5haWRvrvtmFXmUqMd5daJB (private to the first account, so it may need sharing or rebuilding). When the seller replies, add clean text for confirmed SKUs in `database/data/originitems-content.php` and remove them from `hidden`.
6. Pick an SMS provider, and set up Google sign-in keys.
7. Replace sellers' demo GSTIN, PAN and bank details, check demo HSN 4421 for MDF items, and fix Giftkidukan's placeholder stock of 1000.

## What to build next

Offered and not started, roughly in this order:

1. **Khilauna go-live checklist.**
2. **"Sell on Khilauna" landing page** with a lead form. `seller/apply` exists, but nothing sells the idea. Plan: 0% commission early, "we list your products for you".
3. **Return-gift and age-based gift guide pages.**
4. **Seller referral.**
5. **Search S2 to S4:** Meilisearch, typo tolerance, filter counts. Paused by the owner.

Known small items:

- One set of personalisation details per cart line, so two lamps with different names need two orders.
- `/products` adds `?min_price=&max_price=&min_discount=` to the URL with no filters set. This predates D4.
- Admin approval activates draft listings without checking a declaration. Wizard submission does check it, and the buy box rule covers the rest after the cutoff date.
- A product sold from two countries appears under both in the filter, while its page shows only the buy-box seller's country.
- `.claude/worktrees/gracious-mclean-4d0f10` and the `catalog-declarations` branch are stale. Don't reuse them.

## Where the history is

These are on the owner's PC. They should still be there after switching Claude accounts, because they are local files:

- **Memory:** `C:\Users\Pkarn\.claude\projects\D--xampp-htdocs-khilauna-com-shop\memory\` (start at `MEMORY.md`).
- **Full transcripts:** the `.jsonl` files one folder up. The session that wrote this is `3b4d1a0e-d525-44a5-b40a-d3f7adaefd23.jsonl`. It's large, so search it rather than reading all of it.
- **The code's own history:** `git log` messages explain what each change does.
