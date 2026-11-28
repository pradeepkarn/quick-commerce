---
title: Visitor insights
covers:
  - app/Insights
  - app/Console/Commands/PruneInsightsCommand.php
  - resources/views/components/insights
  - resources/views/pages/admin/insights
  - resources/views/components/⚡recommendations.blade.php
verified: c6ba2cb
---

# Visitor insights

The shop records what visitors look at, search for and put in their cart, so it can later recommend products and
send offers. It is first-party: the data stays in our own database. The full spec, with the DPDP rules and the later
phases, is in [the visitor insights spec](/prompts/visitor-insights).

## Reading the data (T2 dashboard)

Admin → **Insights** (`insights.view`), with a period filter (today, 7, 30, 90 days or dates, Indian time):

- **Overview:** totals, visitors per day, the path to an order (viewed → cart → checkout → ordered), where visitors
  came from (outside site or UTM source), devices and campaigns.
- **Products:** most viewed products with add-to-carts, orders and cart rate; products added but not ordered; most
  browsed categories and verticals.
- **Searches:** top searches and searches with no results.
- **Visitors:** recent visitors, searchable by name, email, mobile or visitor ID; each opens a timeline of everything
  they did (`admin/insights/visitors/{id}`).

The numbers come from `App\Insights\InsightsReport` (read-only, top 20 per list). Days are grouped in Indian time in
SQL (`localDateSql()`, one form per database). Orders are matched to products through the listings in each
`order_placed` event (the latest 5,000 orders in the period).

## Recommendations (T3)

`<livewire:recommendations spot="home|product|cart" :product-ids="[…]" lazy />` shows rows of product cards, loaded
when they scroll into view:

- **Home:** "Recently viewed" and "Picked for you" (only for visitors who allowed personalisation), then "Popular right
  now" (shown only with at least four popular products, so it never repeats "New arrivals").
- **Product page:** "Customers also viewed": products viewed by the same visitors in the last 90 days, topped up with
  the same type at the nearest price.
- **Cart:** "You may also like": also-viewed for the cart's products.

`App\Insights\InterestProfile` works out a visitor's interests (product types, brands, price band, viewed and ordered
products, latest searches) from 90 days of events across all browsers of the same customer; a weight halves every 14
days. `App\Insights\Recommender` picks the products; everything it returns is approved, has a buy-box listing and is
in stock. Popular is cached for 30 minutes, also-viewed for 6 hours, a profile for 10 minutes. Admin can switch the rows
off in Settings.

MariaDB note: `products.min_price` is unsigned, so "nearest price" is ordered with a `case` that never subtracts below
zero.

## Segments (T3)

Admin → Insights → **Segments**: saved rules (`insight_segments`) such as "added to cart, no order, 7 days" or "viewed
the Rattles type 3+ times, 30 days". `App\Insights\SegmentQuery` turns rules into a visitor query (up to three
conditions, all must match; optional "no order" checks both order events and real orders; optional "customers only").
Each segment shows counts and the 50 most recent visitors; **Export CSV** (needs `insights.manage`, logged) has
everyone. Cells that start with `=`, `+`, `-` or `@` get a leading `'` so spreadsheets do not run them. Exports are for
planning until the marketing opt-in exists (T4).

## Switching it on

Admin → Insights → **Settings** (permissions `insights.view` to see it, `insights.manage` to change it). Tracking is
**off** until an admin ticks "Record visitor behaviour". Before switching it on, add a few lines to the Privacy Policy saying what is
recorded, why, for how long, and how to change the choice.

While it is on, every shop page shows a cookie banner with two buttons: **Allow personalisation** and **Essential only**.
Nothing is recorded, and no visitor cookie is set, until a visitor allows it. "Cookie choices" in the footer opens the
banner again. A browser sending Global Privacy Control is not asked; its visitor can still allow from the footer.
Changing the banner text in admin asks every visitor again.

## What is recorded

| Event | Recorded by |
|---|---|
| `page_view` | `RecordVisit` middleware, for shop pages (not admin, seller, Livewire requests, feeds or files) |
| `product_view` | the product page's `mount()` |
| `search`, `category_view` | the product list's `rendered()` hook, once per change of words, category or vertical |
| `add_to_cart`, `remove_from_cart` | `CartService::add()` and `remove()` |
| `checkout_started` | `CheckoutIntentService` (cart checkout and Buy Now) |
| `order_placed` | a listener on `OrderPlaced` |

Not recorded: bots, signed-in admin staff, IP addresses listed in admin, and any visitor who chose "Essential only".

All of it goes through `App\Insights\VisitorTracker`. It keeps events in memory and writes them after the response is
sent (straight away in queue jobs and commands), and it never throws into a page. To record something new, call:

```php
app(VisitorTracker::class)->record('type', 'subject_type', $subjectId, ['small' => 'details']);
```

## Visitors and customers

The `kh_vid` cookie holds the visitor's ID (a ULID) for a year. When a signed-in customer does anything, their visitor
is linked to their account and the visitor's earlier anonymous events get the customer's ID too. An order placed from a
payment webhook (no browser) goes to the customer's last visitor that allowed tracking.

## Keeping and deleting

- `insights:prune` runs every night at 04:00 and deletes events older than the retention days set in admin (default
  180), then visitors with nothing left. Consent records are kept for three years as proof of the choice.
- Admin → Insights → **Delete a person's data**: find a customer by email or mobile number, or a visitor by ID, and
  delete their events, visitors and consent records. Their account and orders stay.

## Tables

`insight_visitors`, `insight_events`, `insight_consents`, `insight_settings` (one row, cached for five minutes).
