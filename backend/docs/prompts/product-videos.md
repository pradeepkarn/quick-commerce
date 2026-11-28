# Product videos

A seller adds a short video to a product. The server turns it into a small MP4 every phone and browser plays, with a
poster picture. Admin approves it in QC, and the product page shows it in the gallery.

## Decisions

- **One video per product** for now (the table allows more later). Uploading a new one replaces the old.
- **Who adds it:** the seller who created the product, like the product photos (catalogue content is shared by every
  seller who sells the product).
- **Upload:** MP4, MOV or WebM, up to 100 MB and 60 seconds. Livewire sends it in one request, so PHP, Nginx and
  Livewire's temporary upload all allow 100 MB (photos keep their own 10 MB rule).
- **Processing (queued job, ffmpeg):** read the length and size (ffprobe); refuse anything over 60 seconds or without
  a picture track; convert to H.264/AAC MP4, at most 720 pixels high, `faststart` so it starts playing before it has
  fully loaded; take a poster picture at 1 second; delete the original. Typical result: 5 to 15 MB.
- **Storage:** the public disk under `product-videos/{product id}/`, file names random. Originals wait on the private
  local disk under `product-video-uploads/` and are deleted after processing. Moving to object storage later is a
  disk change.
- **Statuses:** `processing` → `ready`, or `failed` with a reason the seller can read. V2 adds the QC review status.
- **ffmpeg missing** (as on a PC without it): the video fails with "Video processing is not set up on this server".
  The rest of the product works as before.
- **Not doing:** videos in reviews or blog posts, YouTube links, several sizes for different connections, live video.

## Phases

### V1: upload and processing (branch product-videos-v1)

- `product_videos` table and `App\Catalog\Models\ProductVideo`; `App\Catalog\Enums\ProductVideoStatus`.
- `App\Catalog\Contracts\VideoTranscoder` with `FfmpegVideoTranscoder` (Symfony Process); tests use a fake.
- `App\Catalog\Services\ProductVideoService`: `store()`, `process()`, `delete()`; `App\Catalog\Jobs\ProcessProductVideoJob`.
- Config `catalog.videos` (ffmpeg and ffprobe paths, limits, height).
- Seller: a "Product video (optional)" field in the wizard's photo step and on the edit page: upload, status that
  refreshes while processing, preview player once ready, remove.
- Server: install ffmpeg; PHP `upload_max_filesize` 110M, `post_max_size` 120M; Nginx `client_max_body_size` 120M;
  the queue worker's timeout covers a 10-minute job.
- Customers see nothing yet.

**As built:** the trait `App\Catalog\Support\ManagesProductVideo` and `<x-seller.product-video-field>` give both
pages the same field; the job runs on the `database_videos` queue connection (`retry_after` 960) when
`PRODUCT_VIDEO_QUEUE_CONNECTION` says so, else the default queue. Livewire's temporary upload allows the video limit
plus 10 MB, so an oversized video gets the field's own message. Tested on the server: a 1080×1920 clip became 406×720
H.264/AAC in about 2.5 seconds per 5 seconds of video.

### V2: QC and the product page

Planned 2026-11-13. Customers see a product's video only once admin has approved it.

**Review status** (a second field, `review_status`, beside the processing `status`):

| Review status | Meaning | Customers see it |
|---|---|---|
| `pending` | Processed and waiting for admin | No |
| `approved` | Admin approved it | Yes |
| `rejected` | Admin rejected it, with a reason the seller reads | No |

- A video is `pending` once processing finishes (`ready`). Failed videos never reach QC.
- A new video on an **approved product** waits for QC on its own; the product stays on sale and keeps showing its old
  approved video, if any, until the new one is approved. Uploading replaces the old video only on approval.
- Videos already on the server when V2 ships start as `pending`; none are shown until approved.

**Admin, Products & QC:**

- The product review panel shows the video with a player, its length and size, and Approve video / Reject video
  (reason required, shown to the seller).
- A new filter tab **Videos to review** lists products whose video is `pending`, including approved products, so a
  video added later is not missed. The tab shows a count.
- Approving a product that has a `pending` video does not approve the video by itself: each is its own decision.

**Seller:** the video field shows "Waiting for review", "Approved" or "Rejected: reason". A rejected video can be
removed or replaced.

**Product page:**

- In the gallery, a **video tile** comes right after the main photo: the poster picture with a play button and the
  length ("0:20").
- Nothing of the video downloads until it is tapped (`preload="none"`, the poster only). Tapped, it plays in the
  gallery with sound off and controls shown; the customer can turn the sound on.
- Phones: the tile is swipeable like the photos. Tapping opens it in the same full-screen view the photos use.
- `VideoObject` in the product's structured data: name, description, poster as `thumbnailUrl`, `contentUrl`,
  `uploadDate`, `duration`. Only for approved videos.

**Tests:** pending and rejected videos never show on the product page or in structured data; approving shows them;
a new video on an approved product keeps the product on sale and the old video showing; the Videos to review tab and
its count; the seller sees the reason.

**As built (2026-11-13, branch product-videos-v2):** `App\Catalog\Enums\ProductVideoReview`; columns
`review_status`, `review_reason`, `reviewed_at`, `reviewed_by_admin_id`; scopes `awaitingReview()` and `shown()`;
`ProductVideoService::shown()`, `approve()` (removes the product's other videos) and `reject()`; `store()` keeps an
approved video. Admin actions log `product.video_approved` / `product.video_rejected`. The gallery takes a `video`
prop; `App\SEO\Schema\VideoSchema` adds the VideoObject. Tests: `tests/Feature/Catalog/ProductVideoReviewTest.php`,
shared fakes in `tests/Support/ProductVideoScenarios.php`.

### V3: "Watch and shop" Reels on the home page

- A row on the home page titled **Watch and shop**, after the first lamp rows, shown only when at least 3 products
  have an approved video and are on sale.
- Each card is tall (9:16): the poster, the product title, the live price and a "View product" link. Up to 12
  cards, newest videos first; the row scrolls sideways.
- **Tap a card:** a full-screen player opens and plays that video with sound off (tap to turn on). Swipe up or down,
  or use the arrows on desktop, for the next or previous video. Under each video: title, price, and buttons
  **View product** and **Add to wishlist**. Closing returns to the same place on the home page.
- Only the posters load with the page (lazy, small). A video downloads only when it is opened, and the next one
  starts loading only when it is about to be shown.
- The open video is part of the address (`#watch=<product id>`), so the back button closes the player and a shared
  link opens it.
- Visitor insights: a `video_play` event (product) when a video plays for 2 seconds, if the visitor allowed it.
- The row only uses videos admin approved in V2. No separate approval.

**Tests:** the row shows with 3 or more approved videos on sale and hides otherwise; pending, rejected and
not-on-sale products are left out; cards show live prices; no video file is in the page until a card is opened.

**As built (2026-11-13, branch product-videos-v3):** `<x-home.watch-and-shop>` and the home page's `reels()`
computed (videos with a poster, products QC-approved with a buy-box listing). On the lamp home page it sits after
"Gifts under ₹299"; otherwise after "New arrivals". Videos hold their file in `data-src` until shown. `video_play`
is in `InsightEvent::TYPES`, recorded by the home page's `videoPlayed()` for products in the row only. Tests:
`tests/Feature/Storefront/HomeWatchAndShopTest.php`.

### V3b: likes, shares and comments on reels

Planned 2026-11-13. Only in the full-screen Watch and shop player (not the product page gallery). Each reaction
belongs to a product video; when an approved video is replaced, its likes, shares and comments go with it.

**Buttons** on the right side of each video, Instagram style, each with its count under it:
**Like** (heart), **Comment** (speech bubble), **Share** (arrow). The counts are the video's own, shown as
"1.2k" past 999.

**Like (everyone, signed in or not):**

- Tap to like, tap again to unlike. One like per person per video.
- Signed in: kept on the account (`video_likes`: video, user).
- Not signed in: kept for the browser session, like the guest wishlist, with no cookie consent needed (it is
  something the visitor asked for, not tracking). On sign-in the session's likes move to the account; a video the
  account already liked is not counted twice.
- The count is the number of likes rows; it updates at once on the screen.
- Visitor insights: a `video_like` event, only when the visitor allowed tracking (like `video_play`).

**Share (everyone):**

- Phones open the device's own share sheet; computers get the same small menu as the product Share button
  (WhatsApp, Facebook, X, Email, Copy link).
- The shared link opens the reel: `https://khilauna.com/#watch=<product id>`, with `utm_source=share&
  utm_medium=<where>` like product shares.
- Each share is counted (`video_shares`: video, where, signed-in user if any, time). Nothing about a guest is
  kept. A share is counted when the sheet or a menu link is chosen, not when it is actually sent (the site cannot
  know that).

**Comments (signed-in customers only; you approve them first):**

- Tapping Comment opens a panel over the lower half of the video: approved comments, newest first (name shown as
  first name and last initial, "Pradeep K."), and a box to write one.
- Not signed in: the box is replaced by "Sign in to comment", which signs in and comes back to the same reel.
- Up to 300 characters, plain text. Refused with a clear reason: links, email addresses, phone numbers, and the
  words the review rules already block. At most 5 comments per customer per hour.
- A new comment shows to its writer as "Waiting for approval" (only to them); everyone else sees it once approved.
- The count under the button counts approved comments only.
- A customer can delete their own comment.

**Admin: Products & QC → Video engagement** (new page, permission `catalog.qc`):

- One row per video: product, poster, likes, shares (with a breakdown by WhatsApp / Facebook / ... / device),
  comments (approved / waiting), and when it was approved. Sort by likes, shares or comments; newest first by default.
- A **Comments to approve** tab with a count, listing waiting comments with the video, product, customer and text:
  **Approve** or **Reject** (rejected comments are hidden; the customer sees "Not approved"). Approved comments can
  later be hidden too.
- Each action is written to the admin activity log.

**Not doing:** replies to comments, likes on comments, notifying the seller, showing reactions on the product page,
counting views as likes.

**As built (2026-11-14, branch product-videos-v3b):** tables `video_likes` (user_id or a session `guest_token`),
`video_shares`, `video_comments`; `App\Catalog\Services\ReelEngagementService`; `MergeGuestReelLikesOnLogin` on
the Login event. The home page's `#[Renderless]` actions `reelLike`, `reelShare`, `reelComments`, `reelComment`,
`reelDeleteComment`, `reelSignIn` (sets `url.intended` to `/#watch=<id>`); likes are limited to 120 an hour per
IP and shares to 10 per video an hour. Admin page `/admin/catalog/products/videos` (`catalog.qc`), linked from
Products & QC. The review rules have no blocked-word list, so comments refuse links, email addresses, UPI IDs and
phone numbers (own patterns, like the helpdesk's), and rude words are left to admin approval.

**Tests:** guest like, unlike and the move to the account on sign-in without double counting; signed-in like;
counts; share counted per where-shared with the right link; comment needs sign-in; refused text (link, phone,
email); rate limit; waiting comments shown only to the writer; approve / reject / hide in admin and the counts that
follow; the engagement page totals; only `catalog.qc` admins.

### V4 (optional, decide after V3)

- **Video sitemap** (`sitemap-videos.xml`, listed in `sitemap.xml`): each approved video with its product page,
  poster, title, description and duration, so Google can show it in video results.
- **"Watch on Instagram" link:** an optional Instagram Reel link per video, entered by the seller or admin, shown
  as a small link under the video. The video itself still plays from our own server.
- **A Reels page** (`/watch`) with every approved video in the full-screen player, linked from the header if the
  home row is used a lot.

### Not doing

- **Embedding Instagram or Facebook players.** They load Meta's scripts and cookies on our pages (which the
  consent-first Visitor insights would have to ask about first), slow the page, give our site no search value, and
  send shoppers to Instagram instead of the product. We play our own copy of the video instead.
- Autoplay with sound, videos in reviews or blog posts, more than one video per product (the table allows it later).
