# Home page focused on acrylic LED lamps

Almost everything on sale is an acrylic LED lamp (62 of 72 products on 11 Nov 2026), so the home page markets lamps.
It goes back to the general home page by itself when the setting below is cleared.

## Setting

`config/catalog.php` → `home_focus` (`HOME_FOCUS_LAMPS`, default on). The lamp sections draw from **every lamp on sale**
in the shop, in any category: approved, on a live listing, with lamp, light or LED in the title. Name plates,
stickers and toys stay out of them. Off, or with nothing on
sale, the general home page shows as before.

## What the home page shows (below the slides managed in Admin → Pages → Home)

1. **Intro**: "Acrylic LED lamps" heading, how many designs and the lowest price (live numbers), two buttons: all
   lamps, personalised lamps.
2. **Lamp collections**: photo tiles with counts, each opening the product list for that collection. Collections
   are worked out from the products themselves, so new products join automatically:

   | Collection | A lamp is in it when |
   |---|---|
   | Devotional | its title names Krishna, Ganesha, Shiva, Hanuman, Ram, Durga, Lakshmi, Saraswati, Om, Buddha, Sai, Radha |
   | Personalised | it asks the customer for details (name, photo), or its title says name or photo |
   | Couples and love | couple, anniversary, love, heart, valentine |
   | Kids and cartoons | kid, baby, cartoon, birthday, unicorn, superhero, doll, school |
   | Plug-in night lamps | plug-in, plug in, night lamp |
   | Colour-changing | colour/color changing, 7 colour, RGB, multicolour |

   Words are matched as whole words (so "Ram" does not match "frame"). A collection shows only with at least two
   lamps on sale. The list is worked out once every 10 minutes.
3. **Rows of product cards**: new lamp designs; lamps under ₹299; personalised lamps; and the existing
   "Recently viewed / Picked for you / Popular right now" row.
4. **Why our lamps**: only what the products show: an engraved acrylic panel on an LED base, warm white or
   colour-changing light, names and photos on selected designs, and that they suit gifts for birthdays,
   anniversaries and festivals. No claims the shop cannot back (safety marks, warranty, "best").
5. The shop's promises (cash on delivery, returns, verified sellers, help) and the "Sell on Khilauna" call stay.

General rows (categories, deals across everything, top rated, sellers) are left out while the focus is on.

## Product list

`/products?collection=devotional` (and the other keys) lists that collection, titled with its name, with a
"Collection: Devotional lamps" filter chip. An unknown collection is ignored, like an unknown category.

## Not covered by code

The slides at the top and the page-builder "Shop by theme" tiles are managed in Admin → Pages → Home; update their
images and words for lamps there.
