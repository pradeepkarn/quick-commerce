---
title: Brand theme
covers:
  - resources/css/brand.css
  - resources/css/brand-fonts.css
  - resources/views/partials/brand-fonts-preload.blade.php
  - resources/views/components/brand
  - app/Branding/BuiltInBrand.php
  - resources/views/pages/admin/settings/⚡branding.blade.php
  - resources/views/components/app-logo.blade.php
  - resources/views/components/seo-head.blade.php
  - public/brand
verified: b579655
---

# Brand theme

## In one minute

Every page (storefront, customer, seller and admin) uses only the colours in the Khilauna logo. The logo never changes to fit the site; the site follows
the logo. The artwork, every logo version and the brand guide PDF are in `branding/` at the project root.

| Where | Theme |
|---|---|
| Storefront, cart, checkout, orders, account, support | Brand theme |
| Log in, sign up, password pages | Brand theme |
| Seller Center | Brand theme |
| Admin panel and admin sign-in | Brand theme |
| Admin page-content preview | Brand theme (it previews the storefront) |

## How it works

`<body class="brand">` switches it on. `resources/css/brand.css` gives each logo colour a scale of lighter and
darker steps, then points every Tailwind palette at one of them. Existing classes need no change.

| Tailwind classes | Logo colour | Exact logo colour |
|---|---|---|
| `zinc`, `gray`, `slate`, `neutral`, `stone` | Forest green (letters) | `zinc-900` = `#014531`, `zinc-50` = cream `#FFF8EC` |
| `amber`, `yellow` | Sunshine yellow (petal, smile) | `amber-500` = `#FEBA04` |
| `red`, `rose`, `orange`, `pink`, `fuchsia` | Coral (petal, underline) | `red-500` = `#FE6448` |
| `green`, `emerald`, `lime`, `teal` | Leaf green (petal) | `green-400` = `#8AD459` |
| `blue`, `sky`, `cyan`, `indigo`, `violet`, `purple` | Sky blue (petal) | `blue-500` = `#3FB5EB` |

So `bg-zinc-900 text-white` is a forest-green button and `bg-amber-500` is logo yellow. In dark mode, the
greys switch to deeper forest greens.

## Rules for new customer pages

- **Main buttons** ("Add to cart", "Shop now"): `bg-amber-500 text-zinc-900 hover:bg-amber-400`. Yellow with
  white text can't be read.
- **Buy now / Pay**: `bg-orange-600 text-white`, which comes out as dark coral.
- **Normal buttons and links**: forest green (`bg-zinc-900 text-white`, or Flux's accent).
- **Text**: `zinc` 500 and darker on white. The `600` step of every colour is dark enough for text.
- Don't write hex colours or `bg-[#…]` in customer pages. The only exception is the Google button, which must
  keep Google's own colours.
- Headings `h1`–`h3` use Nunito automatically. Body text uses Inter. They are self-hosted WOFF2 files in
  `resources/fonts/`, declared in `resources/css/brand-fonts.css` with a `latin-ext` file for the ₹ sign.
  Customer layouts preload Inter 400 and Nunito 700 (`partials/brand-fonts-preload`).

## Logo, icons and share image

- `<x-brand.logo>` shows an uploaded logo (Admin → Settings → Branding) if there is one. Otherwise customer
  areas show the built-in **full logo with the tagline** from `public/brand/` (the white version in dark mode,
  a 300 px PNG in emails). Every area uses it: storefront, customer account, seller and admin dashboards, and
  emails. The seller and admin sidebars add a small "Seller Center" or "Admin" label next to it.
  `App\Branding\BuiltInBrand` lists the built-in files.
- Sizes: header 72 px tall on desktop (the header is 80 px), 48 px on phones and sign-in pages, 56 px in the
  account sidebar, 48 px in the seller and admin sidebars, about 276 px wide in the footer, 60 px in emails.
- Admin → Settings → Branding shows, for every slot, what the site uses when nothing is uploaded: the built-in
  Khilauna logo, another upload it falls back to (for example the Default logo), or the letter badge. Uploading a
  file replaces it; "Reset to default" goes back to it.
- The favicon, iPhone and Android icons and `site.webmanifest` are in `public/`, and are used on every area
  unless a favicon is uploaded. They show the logo's own "k" under the four petals with the yellow smile, on
  cream (cut from the artwork, not typed).
- Pages with no share image of their own, and no default set in Admin → SEO, use `public/brand/og-image.jpg`.

To change any of these, rebuild from `branding/` (see `branding/README.md`) and copy the files again.
