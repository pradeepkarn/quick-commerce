# Customer API contract (step 2)

Status: **approved by the owner 2026-11-28**, with the suggestions in "Open points" accepted as decisions.
Types: `packages/types/src/` (`@sprynt/types`). The table of every endpoint is `packages/types/src/endpoints.ts`. Backend implemented so far: app config, OTP send/verify/logout, and profile GET/PATCH. OTP can use the Laravel log driver locally; production phone login stays disabled until an SMS provider is configured. API auth changes are not yet tested. Tokens currently expire after 90 days by default (configurable).
The real API client and the mock layer (step 4) both follow these types, so `USE_MOCK=true/false` can't change what a screen gets.

## Ground rules

| Rule | Decision |
|---|---|
| Base | `/api/v1/customer/...`, JSON, keys in **camelCase** |
| Sign-in | Phone OTP → a **Bearer token** kept on the phone in secure storage. No passwords. A token that is sent but unknown or expired always gets **401**, even on endpoints that work signed out; the app then signs out and carries on as a guest |
| Money | **Whole paise** (`14900` = ₹149), never decimals |
| Ids | Strings. Orders and payments use **ULIDs** |
| Time | ISO 8601 in **UTC**; the app shows India time |
| Store | The location check picks a dark store; catalogue, home, search and cart calls send **`X-Store-Id`**, because price and stock are per store |
| Lists | Cursor pages: `{ data, nextCursor }` |
| Errors | `{ error: { code, message, fields?, retryAfterSec? } }` with a fixed list of `code`s the app reacts to (`common.ts`) |
| Every call sends | `X-Device-Id` (random id made on first launch; keys the guest cart), `X-App-Version`, `X-Platform`. Too old an app gets `426 app_update_required` |

## Endpoints

| Area | Endpoint | Sign-in | Store | What it does |
|---|---|---|---|---|
| App | `GET /app/config` | – | – | Brand name, support numbers, min app version, feature switches (COD, tips, coupons) |
| Sign-in | `POST /auth/otp/send` | – | – | Sends the OTP; returns resend/expiry timers |
| | `POST /auth/otp/verify` | – | – | Returns token + user; `isNewUser` asks for a name next |
| | `POST /auth/login` | – | – | Seller app only: email + password from the seller website; same token + user as OTP |
| | `POST /auth/logout` | ✔ | – | Ends this token |
| Profile | `GET /me`, `PATCH /me` | ✔ | – | Name and optional email |
| | `DELETE /me` | ✔ | – | Account deletion (Play/App Store rule) |
| Location | `GET /serviceability?lat&lng` | – | – | Serviceable? Which store, "delivering in X mins", open now |
| | `GET /geo/reverse`, `/geo/autocomplete`, `/geo/place/{id}` | – | – | Map pin → address text; search a place. The map key stays on the server |
| Home | `GET /home` | optional | ✔ | Sections in order: banners, category grid, product rails, offer strip |
| Browse | `GET /categories` | – | ✔ | Category tree with sub-categories |
| | `GET /categories/{id}/products` | optional | ✔ | Products, filter by sub-category, sort, cursor |
| | `GET /collections/{id}` | optional | ✔ | "See all" list from a rail or banner |
| | `GET /products/{id}` | optional | ✔ | Images, sizes, details (shelf life, FSSAI, origin), seller, similar |
| Search | `GET /search`, `/search/suggest`, `/search/trending` | optional | ✔ | Results, type-ahead, popular searches |
| Cart | `GET /cart` | optional | ✔ | Whole cart with the bill |
| | `PUT /cart/items/{variantId}` `{qty}` | optional | ✔ | The +/– buttons; `qty: 0` removes |
| | `DELETE /cart` | optional | ✔ | Empty the cart |
| | `GET /coupons`, `POST/DELETE /cart/coupon` | ✔ | ✔ | Offers list; apply or remove a code |
| | `PUT /cart/tip`, `PUT /cart/address` | ✔ | ✔ | Rider tip; delivery address (re-checks serviceability and fees) |
| Addresses | `GET/POST /addresses`, `PATCH/DELETE /addresses/{id}` | ✔ | – | With map pin, receiver name/phone, default |
| Orders | `POST /orders` | ✔ | ✔ | Place it. Sends `cartVersion`; online methods get Razorpay details back |
| | `POST /orders/{id}/payment/verify` | ✔ | – | Razorpay signature check after payment |
| | `POST /orders/{id}/payment/retry` | ✔ | – | New Razorpay attempt after a failure |
| | `GET /orders`, `GET /orders/{id}` | ✔ | – | List and detail (timeline, bill, delivery OTP, invoice, refund) |
| | `GET /orders/{id}/tracking` | ✔ | – | Status, ETA, rider location (also live, see below) |
| | `POST /orders/{id}/cancel` | ✔ | – | Only before packing (`canCancel`) |
| | `POST /orders/{id}/reorder` | ✔ | ✔ | Puts the items back in the cart |
| | `POST /orders/{id}/rating` | ✔ | – | After delivery |
| Help | `GET /help/topics?orderId` | ✔ | – | Topics with instant answers |
| | `GET/POST /tickets`, `GET /tickets/{id}`, `POST /tickets/{id}/messages` | ✔ | – | Support chat, with photos for damaged/missing items |
| Push | `POST /devices`, `DELETE /devices/{token}` | ✔ | – | Expo push token |

**Live tracking:** private channel `order.{orderId}`, events `status.changed` and `rider.location`.
If the socket drops, the app polls `GET /orders/{id}/tracking` every 15 seconds.

**Push data** opens the right screen: `order_status`, `ticket_reply`, `promo`.

## Rules the server owns (the app never works these out)

1. **The bill.** Item totals, delivery fee, small-cart fee, handling fee, surge, coupon and tip all come in `cart.bill.lines`. The app only draws them. A struck-out fee (`waivedFrom`) shows "FREE".
2. **Paying what you saw.** `POST /orders` sends `cartVersion`. If price, stock or fees changed, the answer is `cart_changed` and the app reloads the cart.
3. **Can I check out?** `cart.canCheckout` + `blockReason` (store closed, below minimum, address not serviceable, items unavailable).
4. **Stock and limits.** `variant.inStock`, `maxQty`, `lowStockQty` ("Only 3 left"). Adding past them gives `out_of_stock` / `qty_limit`.
5. **Guest browsing.** Home, browse, search and the cart work signed out (cart by device id). Coupons, tip, address and checkout need sign-in; the guest cart is merged on sign-in.
6. **Order statuses:** placed → accepted → picking → packed → rider_assigned → picked_up → arriving → delivered, or cancelled / refunded. Payment has its own status (pending, paid, failed, refunded).
7. **Delivery OTP** appears on the order once a rider is assigned.
8. **Seller-aware.** Each product carries its `seller`. Only OriginItems at launch.

## Open points (decided 2026-11-28: the suggestions below were approved)

| # | Question | Decision |
|---|---|---|
| 1 | Online payment not finished: does the store see the order? | No. It stays `placed` + payment `pending`, hidden from the store until `paid`, then cancelled after 15 minutes |
| 2 | Guest browsing before sign-in? | Yes: sign-in only at checkout (fewer drop-offs) |
| 3 | Maps provider for the address pin and search | Google Maps (best Indian addresses), called from the server so the key stays private |
| 4 | Cancel window | Until the order is packed, free |
| 5 | Wallet, referral, scheduled delivery | Later (step 8), not in this contract |

## Not in this contract yet

Rider and store (picker) endpoints come with those apps (step 8). Wallet, referral, offers pages, scheduled slots and order splitting by seller are later.
