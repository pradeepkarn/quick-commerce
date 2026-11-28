# Google Shopping (free listings)

The shop publishes a product feed for Google Merchant Center at:

```
https://khilauna.com/feeds/google-shopping.xml
```

Every buyable product is in it (approved, sold by an approved seller, with a photo, not hidden from search engines
in Admin → SEO), one item per variant. Price and stock are exactly what the product page shows, MRP as the regular
price and a lower selling price as the sale price. The feed refreshes itself at most every 30 minutes.

## Paused products

When a seller pauses a product (My Products → Pause, or an offer set to Inactive on the edit page), it **stays in
the feed for 30 days as `out_of_stock`**, at its paused price, and its product page tells Google the same in its
structured data. Google stops showing it but keeps its approval, so after Resume it is back in stock at the next
fetch with no new review (Google's advice for products that are temporarily unavailable). After 30 days paused, it
is dropped from the feed.

Offers switched off by an admin or an import (for example the Giftkidukan lamps held back for seller review) have no
pause date (`listings.paused_at`) and are never in the feed. Products rejected or blocked in QC, hidden from search
engines in Admin → SEO, or without a photo are left out as before.

## Before you start

The site must be **live and public**: Google reads the feed and visits every product page, and reviews the whole
site. Make sure that:

- `APP_ENV=production` on the server (otherwise robots.txt blocks everything, including the feed);
- products are imported and have prices;
- the policy pages are final and linked in the footer of every page: `/pages/shipping-policy` (free delivery, 3 to 7
  days), `/pages/return-policy` (7-day returns; personalised items only when faulty), `/pages/contact-us`
  (support email), `/pages/terms-and-conditions`, `/pages/privacy-policy`. Shipping and Returns were added on
  2026-11-09 by a migration; edit them in Admin → Pages. Use the same delivery time and return window in Merchant Center;
- the site is on HTTPS.

## Setting up Merchant Center (free)

1. Go to [merchants.google.com](https://merchants.google.com/) and create an account for Khilauna, country India.
2. **Business info → Website**: enter `https://khilauna.com` and verify it. Choose the HTML tag method and paste
   the tag into **Admin → SEO → Search engine verification → Google**; it is the same field Search Console uses.
3. **Shipping and returns**: add your shipping cost and delivery time for India, and your return policy (link to
   your Returns page). Google requires both.
4. **Products → Add products → Add products from a file → Enter a link to your file**:
   - URL: `https://khilauna.com/feeds/google-shopping.xml`
   - Fetch: daily.
5. Opt in to **free listings** (Growth → Manage programs). Paid Shopping ads are optional and separate.

Approval usually takes a few days. Check **Products → Needs attention** afterwards; Google lists any item it rejected
and why.

## Things that help approval and sales

- **Clean titles**: many imported titles carry internal codes (e.g. `TABLE LAMP04GKD-NARUTOLAMP009`). Google and
  customers both prefer plain titles such as "Naruto 3D Acrylic Night Lamp, Warm White, 22 cm".
- **Real descriptions**: most imported products have none; the feed then sends a short factual line (title,
  product type, brand, category). A few sentences per product convert much better.
- **Barcodes (GTIN)**: products with a barcode in their variant send it as `gtin`; the rest are marked as having no
  identifier, which Google accepts for own-brand and handmade goods.

## Product pages' shipping and returns data

Every product page's structured data (`App\SEO\Schema\ProductSchema`) tells Google the same as the policy pages:
free delivery across India (`shippingDetails`: 0 to 2 days to send, 2 to 5 days with the courier) and returns within
the product type's window with a free pickup (`returnMethod` ReturnByMail, `returnFees` FreeReturn). Product types that
cannot be returned say `MerchantReturnNotPermitted`. Search Console's merchant listings report asks for these fields.
If delivery times or the return rules change, change them here, on the policy pages and in Merchant Center together.
