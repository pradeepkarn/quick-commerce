# Wishlist and product sharing

Shoppers can save products for later and share a product with family. Both work without signing in.

## Wishlist

- A **heart** on every product card and on the product page saves the product; pressing it again removes it. The
  heart fills in for saved products everywhere on the page (one list shared by every heart, no page reload).
- **Guests:** the list lives in their session (up to 100 products), so it is there until the browser session ends.
- **Signed-in customers:** the list is stored in the database (`wishlist_items`: user, product, when added; one row per
  product), so it follows them across devices, up to 200 products.
- **Signing in or signing up moves the guest list into the account.** Products already in the account's list are not
  added again; the oldest saved date is kept. The session list is then cleared. This runs for every way of signing
  in (password, mobile OTP, Google), like the cart merge.
- **Wishlist page** (`/wishlist`, linked from a heart in the header with the count, and from the customer
  dashboard): the saved products as cards, newest first. Products no longer on sale stay on the list, marked
  "Not available right now", with Remove; they come back when they are on sale again.
- Deleting a product removes it from every list. Sellers' own products can be saved like any other.
- Saving is recorded for visitor insights as `add_to_wishlist` (only for visitors who allowed it).

Requests: `POST /wishlist/{product}` toggles (JSON: saved or not, new count), CSRF-protected and limited to 60 a
minute. The header count and hearts read one small list the page loads with.

## Share

On the product page, a **Share** button:

- On phones and tablets (touch screens whose browser supports it) it opens the device's own share sheet (WhatsApp,
  Instagram, messages…) with the product title and link.
- Otherwise a small menu: **WhatsApp**, **Facebook**, **X**, **Email** and **Copy link** ("Link copied").
- Shared links carry `utm_source=share&utm_medium=<where>` so visitor insights can show what sharing brings in. The
  page's canonical address stays the plain product link, so search engines see one address.

## Phase

One phase (branch `wishlist-share`): table, guest list and merge on sign-in, hearts and header count, wishlist page,
share button, tests.
