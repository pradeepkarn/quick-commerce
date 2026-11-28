---
title: AI help for sellers
covers:
  - app/Ai
  - config/ai.php
  - resources/views/pages/seller/⚡products-create.blade.php
  - resources/views/pages/admin/⚡sellers-show.blade.php
verified: 089c027
---

# AI help for sellers (photos → category, title, description)

When a seller adds a product, photos come before the title and description (the wizard's step 3), so every product
has at least one photo. With AI switched on, the seller can then:

- **Suggest a category** (step 1, "Not sure which category? Let AI suggest"): upload a photo and/or type a few
  words, and AI picks up to three of our own active verticals. The seller taps one or searches as usual. The photo
  carries over into the photos step.
- **Write with AI** (step 4, details): AI looks at the product's photos and fills the title, description,
  highlights, generic name and any blank specs it can see. The seller edits everything before continuing, and QC
  still reviews the product.

Code: `app/Ai` (drivers, `AiAccess`, `ProductCopyWriter`, `CategorySuggester`), `config/ai.php`, the wizard in
`resources/views/pages/seller/⚡products-create.blade.php`, and the admin switch on
`resources/views/pages/admin/⚡sellers-show.blade.php`.

## Turning it on

1. Pick one provider for the whole site in `.env`, then `php artisan optimize`:

   ```
   AI_PROVIDER=claude        # or openai, gemini, none
   AI_API_KEY=...
   AI_MODEL=                 # optional; blank uses the default in config/ai.php
   ```

   Defaults: Claude `claude-opus-5-5`, OpenAI `gpt-4.1-mini`, Gemini `gemini-4-argon`. For a cheaper Claude
   model set `AI_MODEL=claude-haiku-5-5`.

2. Switch it on per seller: **Admin → Sellers → a seller → AI Product Writing** (needs the *sellers.manage*
   permission). It is off for every seller until an admin turns it on.

With `AI_PROVIDER=none`, no key, or the seller switched off, the AI buttons are hidden and the server refuses the
request even if someone calls it directly.

## Limits

| Limit | Default | Where |
|---|---|---|
| Per seller per day (resets at midnight India time) | 20 | `AI_DAILY_LIMIT_DEFAULT`, or a number on the seller's admin page |
| AI writes for one product | 3 | `AI_PER_PRODUCT_LIMIT` |
| All sellers together per day | 500 | `AI_DAILY_LIMIT_TOTAL` |

Only requests that came back and filled the form count. Failed or timed-out requests are logged but cost the seller
nothing. Every request is in the `ai_requests` table (seller, product, feature, provider and model, succeeded or
failed, error, time taken).

The seller's admin page shows their use today, the last 30 days, products they submitted, and how QC treated
AI-written products, as a guide for their limit (about 1.5 × the products they add a day; switch off if QC keeps
rejecting AI-written products).

## What is sent

- Up to 3 photos (main photo first), each shrunk to 1024 px on its longest side and sent as a JPEG inside the
  request. Stored photos are not changed. Links are not used, because the provider cannot reach a local or
  private site.
- The category path, the brand name, and the product's non-variant attributes with their allowed values.
- For category suggestions: the list of active verticals (id and path), the seller's words, and their photo.

## What AI is not allowed to write

The instructions forbid, and `ProductCopyWriter` also removes, any sentence or highlight that claims safety,
certification or testing (BIS, ISI, non-toxic, BPA-free, child-safe), an age range ("3+", "18 months"), a warranty,
or "best", "original", "cheapest". Only the seller can vouch for those. Spec answers are kept only for real
attributes with an allowed value, and specs the seller already chose are never overwritten. Category suggestions
that are not an active vertical are dropped.

## Staff: blog drafts

Staff with the `blog.ai` permission can ask the same provider for a blog draft (see [Blog](/blog)). Their requests
count towards `AI_DAILY_LIMIT_TOTAL` and their own `AI_STAFF_DAILY_LIMIT`, and are logged with `admin_id`. The
claim rules live in `app/Ai/Support/ClaimFilter.php`, shared by the product writer and the blog drafts.

## Tests

`tests/Feature/Ai/AiProductHelpTest.php` fakes all three providers, so tests never call a real API.
