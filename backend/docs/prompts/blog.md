# Blog: spec

Agreed 2026-11-08. A staff-written blog with tags and SEO, that links and promotes products, with AI help writing
drafts. Built in three phases on their own branches, each stopped and reported before the next.

## Goals

- Bring search traffic with useful posts (buying guides, gift ideas, product spotlights).
- Every post sends readers to products: live product cards, never stale prices.
- Product pages link back to the posts that feature them, so both rank better.
- Staff only. Sellers do not write posts, and there are no comments.

## B1: blog, tags, SEO

Built and pushed 2026-11-08 (5347001).

### Posts

| Field | Notes |
|---|---|
| Title | Required, up to 160 characters. The page's only `<h1>`. |
| Slug | Made from the title, editable, unique, lowercase letters, numbers and hyphens. |
| Summary | Up to 300 characters. Shown on cards; the default meta description. |
| Body | Markdown, rendered by the existing `MarkdownSanitizer` (raw HTML stripped, unsafe links removed). Headings start at `##`. |
| Cover image | Optional, uploaded through `MediaUploadService` (content media library, WebP copy, alt text required). The default share image. |
| Tags | Any number. Typed in; new tags are created on save. |
| SEO | Meta title (up to 70), meta description (up to 160), "Hide from search engines". Blank means automatic. |
| Status | Draft or Published. Published with a future date shows as **Scheduled** and appears on its own at that time; no cron needed. |
| Author | The admin who created it, for the admin list only. The storefront says "Khilauna Team". |

### Tags

Name, slug, optional description. Managed on their own admin page; deleting a tag removes it from posts.
A tag page with fewer than 3 visible posts is `noindex, follow` and left out of the sitemap, so thin pages do not
hurt the site.

### Storefront

| URL | Page |
|---|---|
| `/blog` | Newest visible posts, 12 a page, with cover, title, summary, date and tags. |
| `/blog/{slug}` | The post: cover, title, date, reading time, body, tags, up to 3 related posts (shared tags first, then newest). |
| `/blog/tag/{slug}` | Visible posts with that tag. |

Visible means Published with a publish date now or earlier. Anything else is a 404 on the storefront.

SEO on the post page: title (meta title or post title), description (meta description, else summary, else the
start of the body), canonical URL, `og:type` article, share image (cover), JSON-LD `BlogPosting` (headline,
description, image, dates, author and publisher Organization) and `BreadcrumbList` (Home, Blog, post).

`sitemap-blog.xml`, listed in `sitemap.xml`: `/blog`, every visible post not hidden from search engines, and tag
pages with 3 or more visible posts.

A **Blog** link in the storefront footer.

### Admin

| Permission | Allows |
|---|---|
| `blog.view` | See posts and tags. |
| `blog.manage` | Create and edit posts and tags, save drafts, upload covers. |
| `blog.publish` | Publish, schedule, unpublish and delete posts. |

Admin → Blog: list with status filter (Draft, Scheduled, Published) and search; the editor with a markdown
toolbar and a Preview tab; and Admin → Blog → Tags.

A cover image used by a post cannot be deleted from the media library.

## B2: products in posts

Built 2026-11-08. "Products in this post" is titled **Shop this post** on the site.

- In the editor, staff search products by title, UPID, brand or seller, and insert `[[product:UPID]]`.
  Categories and verticals insert `[[category:slug]]` and `[[vertical:slug]]`.
- On the storefront each product code becomes a live product card (photo, current buy-box price, link). A product
  that is no longer for sale shows nothing. Category and vertical codes become links to the filtered list.
- A "Products in this post" strip under the post.
- Product pages show "Featured in our blog" with the visible posts that include them.
- Unknown codes are dropped when rendering; the editor warns about them before saving.

## B3: AI drafts

Built 2026-11-08. Staff daily limit `AI_STAFF_DAILY_LIMIT` (default 30).

- Staff pick a subject: one product (spotlight), a vertical (buying guide with its best 5 to 8 approved, in-stock
  products) or a category (gift ideas across its verticals), plus a length.
- The server sends only facts the site already holds: titles, descriptions, highlights, specs, and main photos.
- The answer is a draft post (title, summary, markdown body, tags, meta title and description). Product codes are
  kept only for products that were sent; no prices are written into text; the same unverifiable-claim filter as the
  product writer removes safety, certification, age and "best/cheapest" claims.
- Saved as a Draft only; staff edit and publish it.
- `blog.ai` permission, a daily limit for staff, and every request in `ai_requests`.

## Not doing

Comments, seller-written posts, a visual (word-processor) editor, RSS (can come later).
