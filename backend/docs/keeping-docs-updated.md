# Keeping the docs up to date

A page that describes old code misleads people. These rules keep the docs true with little effort.

## The one rule

**When you change how a module works, update its page in the same commit.** A reviewer should see the code change and
the doc change side by side.

Small changes (renaming a variable, fixing a typo, a refactor that keeps the behaviour) do not need a doc change.

## How each page knows what it covers

Every module page starts with a few lines like these:

```yaml
---
title: Payments
covers:
  - app/Payments
  - config/payments.php
verified: 90aebc1
---
```

- `covers` lists the folders and files the page explains.
- `verified` is the commit the page was last checked against.

## Finding pages that are out of date

Run:

```bash
npm run docs:stale
```

It looks at each module page and lists any whose covered code has changed since its `verified` commit, with the
commits that changed it:

```
✗ docs/modules/payments.md: 2 change(s) to its code since 90aebc1
    a1b2c3d Add PhonePe gateway
    d4e5f6a Payments: retry failed refunds
✓ docs/modules/orders.md: up to date (checked at 90aebc1)
```

A commit that changes the code **and** its page together does not count: the page was updated with it.

For each page marked ✗:

1. Look at those commits and change the parts of the page they affect.
2. Set `verified` to the current commit:

```bash
git rev-parse --short HEAD
```

If the commits did not change anything the page describes, just update `verified`.

## Writing so it stays true

- **Link to files, not line numbers.** Line numbers change with every edit. Write the method name in the text, for
  example "`OrderService::place()` checks the payment method".
- **Keep the same sections** on every module page, so an update is "change the step that changed".
- **Describe behaviour, not every line.** Explain what happens and why; the code holds the details.
- **Use the plain-language rules** in the [docs spec](/prompts/docs).

## Adding a page for a new module

1. Copy an existing module page, for example `docs/modules/payments.md`.
2. Fill in `covers` and `verified`, then each section.
3. Add it to the sidebar in `docs/.vitepress/config.mts` and to the table on the [overview](/overview).
4. Check it builds:

```bash
npm run docs:build
```

## Viewing the site

```bash
npm run docs:dev
```

Then open the address it prints (usually `http://localhost:5173`). Every page has an **Edit this page** link that opens
its Markdown file on GitHub.
