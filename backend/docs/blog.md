---
title: Blog
covers:
  - app/Blog
  - app/SEO/Schema/BlogPostingSchema.php
  - resources/views/pages/admin/blog
  - resources/views/pages/storefront/⚡blog-index.blade.php
  - resources/views/pages/storefront/⚡blog-show.blade.php
  - resources/views/pages/storefront/⚡blog-tag.blade.php
  - resources/views/components/blog
  - resources/views/pages/storefront/⚡product-show.blade.php
  - app/Ai/Support/ClaimFilter.php
verified: 31e52c5
---

# Blog

Staff write posts in **Admin → Blog**. Readers find them at `/blog`, `/blog/{slug}` and `/blog/tag/{slug}`.
The full plan, including products in posts (B2) and AI drafts (B3), is in `docs/prompts/blog.md`.

## Who can do what

| Permission | Allows |
|---|---|
| `blog.view` | See posts and tags in admin. |
| `blog.manage` | Write and edit drafts, upload covers, manage tags. |
| `blog.publish` | Publish, schedule, unpublish, delete, and edit posts that are already live. |
| `blog.ai` | Ask AI for a draft (with `blog.manage`). |

A writer without `blog.publish` can prepare drafts, and someone who can publish puts them live.

## Writing a post

- The body is markdown. Start sections with `## Heading`; the title is the page's only `<h1>`, and any `#` heading in
  the body is shown as `<h2>`.
- Raw HTML and scripts are stripped (`MarkdownSanitizer`). Links to other sites get `rel="nofollow noopener"` and
  open in a new tab.
- Tags are typed with commas. New ones are created on save.
- The cover goes into the content media library with its description. A media file used as a cover cannot be
  deleted from the library.
- **Scheduling:** pick a date and press Schedule. The post is stored as published with a future date and appears on
  its own at that time; nothing needs to run on the server.

## Products, categories and verticals in a post

In the editor, **Add to post** finds approved products by title, UPID, brand or seller, and active categories and
verticals by name. **Insert** puts a code at the cursor:

| Code | On the blog |
|---|---|
| `[[product:UPID]]` on its own line | A live product card: photo, current best price, rating. Several product lines together make one row. |
| `[[product:UPID]]` inside a sentence | A link to the product, named by its title. |
| `[[category:slug]]`, `[[vertical:slug]]` | A link to the filtered product list, named by the category or vertical. |

- A product shows only while it is **listed**: approved, with a live best offer (`buy_box_listing_id`). Otherwise its
  card and links disappear and come back on their own. Prices are never typed into the text, so they cannot go stale.
- Under the editor, staff see which codes will not show (unknown, inactive, not for sale) before saving.
- On every save, `BlogEmbeds::syncProducts` stores the products a post names in `blog_post_product`, in order.
  That list drives **Shop this post** under the post (listed products only) and **Featured in our blog** on each
  product page (up to 3 published posts).

## Drafts written by AI

**Admin → Blog → Write with AI** (`BlogDraftWriter`). Staff pick what the post is about, a length (about 450, 800
or 1,300 words) and an optional angle ("return gifts for a 5th birthday party"):

| Subject | Post | Products AI may feature |
|---|---|---|
| One product | A spotlight | That product (its photos are sent too) |
| A vertical | A buying guide | Up to 8 listed products in it |
| A category | Gift ideas | Up to 2 listed products from each of its verticals, 8 in all |

- AI gets only facts the site holds: titles, brands, category paths, generic names, highlights and descriptions,
  each with its `[[product:UPID]]` code, plus the category and vertical codes it may link.
- It is told to write like a person, not a machine (`BlogDraftWriter::instructions()`): everyday words a Class 8
  student understands, most sentences under 15 words, "you" and small real-life examples, no warm-up opening and no
  "In conclusion", no dashes joining sentences, and a list of words and phrases that sound like AI ("delve",
  "elevate", "whimsical", "look no further", "in today's fast-paced world"…) that it must never use. Changing the
  instructions also means older saved AI answers are not reused, since the saved-answer key includes them.
- Its answer is cleaned before saving (`ClaimFilter`): product codes it was not given are removed, as are
  category and vertical codes it was not given; sentences, list items and headings with prices or claims only a
  seller can vouch for (safety, certification, age ranges, "best", "original", "cheapest") are dropped; a `#`
  heading becomes `##`. If no product code is left, the products are listed under "Picks from the shop".
- The result is a **Draft** with title, summary, tags and search title and description filled in. Staff open it in
  the editor, check it and publish as usual. AI never publishes.
- Limits: `AI_STAFF_DAILY_LIMIT` drafts per member of staff a day (default 30), within the site-wide
  `AI_DAILY_LIMIT_TOTAL`. Every request is in `ai_requests` with the `admin_id` (seller requests have
  `seller_profile_id`).
- AI must be set up in `.env` (see [AI help for sellers](/ai-product-help)); without it the page says so and sends
  nothing.

## SEO

- Meta title and description on the post; blank uses the title and the summary (or the start of the body).
- Each post page has a canonical URL, `og:type` article, the cover as the share image, and JSON-LD `BlogPosting`
  and `BreadcrumbList`.
- "Hide from search engines" sets `noindex, follow` and leaves the post out of the sitemap.
- A tag page is `noindex, follow` until it has 3 published posts (`BlogTag::MIN_INDEXABLE_POSTS`), and only then
  goes into the sitemap. A tag with no published posts is a 404.
- `sitemap-blog.xml` is listed in `sitemap.xml` and is not cached, so a scheduled post appears in it the moment it
  goes live.

## Tests

`tests/Feature/Blog/BlogTest.php`.
