# Visitor insights

Learn what visitors want from the shop, anonymous or signed in, so the shop can later recommend products and send
offers. First-party only: the data stays in our database; nothing goes to third-party trackers.

## Rules (India, DPDP Act 2023)

- **Consent first.** A banner asks "Allow personalisation" or "Essential only". Until a visitor allows it, no
  behaviour is recorded and no visitor cookie is set; the shop still works (cart, sign-in, checkout use their own
  essential cookies). A browser sending Global Privacy Control (`Sec-GPC: 1`) is treated as "Essential only" unless
  the visitor allows it on the banner.
- Each choice is recorded with its time and the banner's version; changing the banner text raises the version and
  asks again. Visitors can change their choice at any time from the footer ("Cookie choices").
- **Children:** the Act forbids tracking or targeted advertising aimed at children. Shoppers here are parents and
  gift buyers; insights and offers are for adult shoppers and never target a child.
- **Marketing** (email, WhatsApp, SMS offers) needs its own opt-in later (T4); browsing consent is not enough.
- **Retention:** events are deleted after the retention period set by admin (default 180 days).
- **Erasure:** admin can delete everything recorded about a customer or a visitor on request.
- The Privacy Policy says what is recorded, why, for how long, and how to withdraw (admin updates the page text).

## What is recorded (T1)

A **visitor** (`insight_visitors`, ULID in the `kh_vid` cookie for a year, set only after consent): first and last
seen, first referrer, landing page, UTM source / medium / campaign, device (mobile, tablet, desktop), the signed-in
user once known, consent choice and version.

**Events** (`insight_events`): visitor, user (when known), type, subject (product, category, vertical), path, search
words and result count, small details (price, quantity, order total), time.

| Type | When |
|---|---|
| `page_view` | a storefront page is opened (full page loads) |
| `product_view` | a product page is opened |
| `search` | a search with its words and how many products were found (zero-result searches show gaps) |
| `category_view` | a category or vertical is browsed |
| `add_to_cart`, `remove_from_cart` | cart changes |
| `checkout_started` | checkout is opened |
| `order_placed` | an order is placed |

Not recorded: bots and crawlers, admin staff, addresses admin excludes, admin and seller areas, background requests.
No fingerprinting, no keystrokes, no form contents.

**Signing in or signing up links the visitor to the account**, and the visitor's earlier anonymous events get the
user too, so a customer's history follows them across devices.

Recording happens after the response is sent, so pages are not slowed; a failure to record never breaks a page.

## Admin → Insights

- T1: **Settings**: tracking on/off, retention days, IP addresses to exclude (the team's own), banner text; and
  **Delete data** for a customer (by email or phone) or a visitor ID. Permissions `insights.view`, `insights.manage`.
- T2: dashboard (visitors, top products, categories and searches, zero-result searches), the path to an order (viewed
  → cart → checkout → ordered), one visitor's timeline.
- T3: interests per visitor (categories, verticals, price band; older activity counts less), segments ("viewed lamps
  3+ times, no order", "cart left in the last 7 days") with export, on-site recommendations.
- T4: offers by channel (abandoned-cart email, WhatsApp) with a marketing opt-in.

## T2: dashboard (Admin → Insights)

Everything is for a chosen period: today, 7 days (default), 30 days, 90 days, or from and to dates. Days are Indian
time. Only visitors who allowed personalisation are counted, so the numbers are a sample, not every visit.

- **Overview:** visitors, page views, product views, searches, add-to-carts and orders in the period, with a line of
  visitors and page views per day. Devices (mobile, tablet, desktop), where visitors came from (the outside site, or
  "Direct"), and campaigns (UTM source / medium / campaign).
- **Products:** most viewed products with views, unique visitors, add-to-carts, orders and add-to-cart rate; and
  products often added to the cart but not ordered.
- **Searches:** top searches with how often and the average number of results, and **searches with no results** (what
  to stock or what to name better). Words are compared in lower case.
- **Categories:** most browsed categories and verticals.
- **Path to an order:** visitors who viewed a product → added to cart → started checkout → ordered, with the share at
  each step and the drop-off.
- **Visitors:** the most recent visitors (device, came from, first and last seen, events, linked customer), searchable
  by email, mobile number or visitor ID. Opening one shows their **timeline**: every event in order with the product,
  category or search, and the page.

Permission: `insights.view` (the settings and deletion stay on their own page under `insights.manage`). Read-only; no
new tables. Numbers come straight from `insight_events` with indexes on type and time; heavy lists are limited to
the top 20.

## T3: interests, recommendations and segments

### Interest profile

Worked out from a visitor's events in the last 90 days, together with every visitor linked to the same customer, so
history follows a signed-in customer across devices. Each event adds weight to what it points at, and older activity
counts less (the weight halves every 14 days):

| Event | Weight |
|---|---|
| product view | 1 to its product type (vertical) and brand |
| category browse | 1 to that category's types, or to that type |
| add to cart | 3 |
| checkout started | 4 |
| order placed | 2 (they may want more of the kind, but not the same product) |

The **price band** is the middle half of the prices of the products they looked at or carted. Search words are kept
as the latest five searches. Profiles are worked out when needed and cached for ten minutes; no new tables.

### On-site recommendations

Every recommendation is an approved product with a live buy-box listing, in stock, never one the customer already
ordered. Rows load after the page (Livewire lazy), so pages are not slowed; an empty row is not shown. On the home
page "Popular right now" needs at least four popular products, so it never repeats "New arrivals".

| Where | Row | Needs consent |
|---|---|---|
| Home | **Recently viewed** (latest viewed, not ordered) | yes |
| Home | **Picked for you**: in their top types, close to their price band, popular first, not ones just viewed | yes |
| Home | **Popular right now** (most viewed and carted by everyone in the last 14 days), for visitors with no history or no consent | no |
| Product page | **Customers also viewed**: viewed by the same visitors in the last 90 days, then same type and similar price | no |
| Cart | **You may also like**: also-viewed for what is in the cart | no |

"Popular" and "also viewed" are counts across many visitors, so they are shown to everyone; the personal rows only
appear for visitors who allowed personalisation. Admin can switch recommendations off (Settings).

### Segments (Admin → Insights → Segments)

A segment is a saved list of rules; all must match:

- did **[viewed a product / browsed / searched / added to cart / started checkout / placed an order]**
  **[any / in a category / of a type / a product]** at least **N** times in the last **D** days;
- optionally **did not** place an order in the last D days;
- optionally **signed-in customers only**.

Each segment shows how many visitors and customers match, a preview of them (customer, device, last seen, matching
events), and **Export CSV** (customer name, email, mobile, visitor ID, matching events, last seen). Ready-made
examples: "Left something in the cart (7 days)", "Viewed one type 3+ times, no order (30 days)", "Searched, found
nothing (30 days)".

Exports are for planning only: contacting people waits for the marketing opt-in in T4, and the segments page says so.
Viewing segments needs `insights.view`; saving and exporting need `insights.manage`, and each export is logged.

## Phases

- **T1** (branch `visitor-insights-t1`): consent banner and records, visitor cookie, events, linking on sign-in,
  retention clean-up, admin settings and data deletion.
  Built 2026-11-10 (developer notes: [Visitor insights](/visitor-insights)).
- **T2** (branch `visitor-insights-t2`): the dashboard and visitor timeline above. Built 2026-11-10.
- **T3** (branch `visitor-insights-t3`): interest profiles, recommendation rows, segments with export. Built 2026-11-10.
- T2.1 (sessions, bounce rate, time on site, location without storing IPs) and T4, each on its own branch.
