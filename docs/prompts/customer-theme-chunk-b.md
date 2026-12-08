# Handover: chunk B, branded UI polish for the WaahShop customer app

You're working in the WaahShop quick-commerce monorepo at `D:\xampp\htdocs\sprynt`:

- **Customer app:** Expo, in `apps/customer`.
- **Shared UI:** `packages/ui`.
- **Backend:** Laravel 13, in `backend/`.

**Read `docs/prompts/customer-theme.md` first.** Its "Ground rules" and "When you finish each chunk" sections apply in full:

- never touch Khilauna;
- don't read `.env` files;
- commit at the end, **don't push**;
- keep quotes and CRLF line endings, and don't run Prettier;
- test locally only, never against live;
- the design must be original, not a copy of Blinkit, Zepto or Instamart.

Chunk B's list is in that file under "Chunk B". This prompt adds what chunk A left behind and what to watch for.

## Where chunk A left things (live on main: 418810f, 3b8cc34)

- **Theme in code:**
  - `useTheme()` in `apps/customer/src/lib/theme.tsx` gives `colors.primary` and `colors.accent` as 50–900 + DEFAULT scales, plus `headerStyle` (`solid` | `gradient` | `pattern`) and `logo`.
  - `UiThemeProvider` in `packages/ui/src/theme.tsx` passes the same colours to `Button` and `AddStepper`.
- **Tailwind classes:** `bg-primary`, `bg-primary-50`, `text-accent` and the like follow the theme through CSS variables.
  - **Don't use opacity modifiers on theme colours** (`bg-primary/20`, `border-accent/30`). They produce no style, because the variables hold hex values. Use a lighter shade (`primary-100`, `primary-200`) or a style `opacity`.
- **Readability:**
  - `contrastRatio(a, b)` is exported from `src/lib/theme.tsx`.
  - Any accent-coloured text on a primary background must fall back to white when the ratio is below 4.5. See `labelTone` in `src/components/ShopHeader.tsx` and do the same for any new accent-on-primary text.
- **Status bar:**
  - Dark icons by default.
  - `ShopHeader` switches to light icons only while focused, using `useFocusEffect`.
  - Any new screen with a coloured top band must do the same; don't change the global default.
- **Header:** `ShopHeader` already shows the logo, the delivery label, the address, the store switcher, the search box and the `headerStyle` decorations. Polish it; don't rebuild it.
- **Categories:** the `Category` type already has `image` (`packages/types/src/catalog.ts`).
  - Locally, categories have no real images, so the tile shows the lavender placeholder picture.
  - Build a branded fallback for when the image is missing (for example an icon or initial on `bg-primary-50`), and check what admin category editing offers before adding anything to the backend.
- **Spinners:** `ActivityIndicator` is used in about 14 customer files. Replace them with skeletons only on home, category, search and the product page. Leave the others.

## Order of work

Do the list in this order and screenshot each step at 375×812, before and after:

1. Product card (`packages/ui/src/ProductCard.tsx`, `PriceTag.tsx`, `Badge.tsx`, `AddStepper.tsx`).
2. Home header polish and category tiles.
3. Skeleton loaders (a small shared `Skeleton` component in `packages/ui`).
4. Empty states: cart, search, orders, no store nearby. Use original simple icon compositions; don't add image files you didn't make.
5. Consistent spacing, rounding and section headers on the product page, cart, checkout and orders.

`packages/ui` is shared with the seller and rider apps. After changing it, run `npx tsc --noEmit` in all three apps, and make sure the seller and rider screens that use those components still look right.

## How to test

- Start the `backend` and `customer-web-local` previews from `.claude/launch.json`.
- Publish each preset on the local backend with tinker, for example `app(App\Branding\Services\AppThemeService::class)->publish('#15803D','#BEF264','gradient')`. Check each screen in:
  - default purple;
  - Fresh Green;
  - Festive (`#C2410C`, `#FDE047`, `pattern`).
- Finish with `resetToDefault()`.
- After switching themes, clear `localStorage` key `sprynt.theme` and reload.
- The customer app needs a delivery spot in `localStorage` key `sprynt.spot` (format is in the main prompt).
- Log in as a local customer to see orders and the cart.
- Use only local data and test accounts.

## Not in this chunk

- Banners and seasonal themes: that's chunk C.
- Dark mode.
- Any change to prices, the cart logic or the checkout flow. This chunk is visual only.

## Report

Use the table described in the main prompt:

- what changed, screen by screen;
- checks with test counts;
- any migrations (ideally none);
- screenshots in all three themes;
- what still needs a real phone (status bar, skeleton feel, tap targets).

Then stop.
