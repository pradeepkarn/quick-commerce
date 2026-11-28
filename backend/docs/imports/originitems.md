# Importing the originitems.com catalog

How to bring the real products from originitems.com into any install of this shop: local, staging.khilauna.com,
staging.giftkidukan.com, or live. The same steps work on every server; nothing here is tied to one domain.

The import is safe to repeat. Every product is remembered by its OriginItems id, so a second run **updates**
prices, stock, text, brand names and URLs instead of creating duplicates, and adds only photos it has not
imported yet. An applied run can be undone with one command.

On Hostinger, run PHP as `/opt/alt/php83/usr/bin/php` (the default `php` is 8.2).

## 1. Deploy the code

```bash
git pull origin master
/opt/alt/php83/usr/bin/php $(which composer) install --no-dev --optimize-autoloader
php artisan migrate --force
```

## 2. Remove demo data (only on an install that has it)

Deletes every customer, seller, product, order, return, payout and support ticket, with their uploaded files.
Keeps admins, branding, fee schedules, helpdesk settings and CMS pages. **There is no undo: back up first.**

The command is switched off by default and deletes nothing. It runs only while `.env` has
`DEMO_PURGE_ENABLED=true` (then `php artisan optimize`). **Never set this on a site with real orders**, and
remove the line again straight after use.

Even when switched on, it refuses on a shop that has a payment captured in live mode or a package booked
with a courier.

```bash
php artisan demo:purge --force
```

## 3. Create the two sellers

```bash
php artisan db:seed --class=OriginItemsSellersSeeder --force
```

Creates **Origin Items** (store `origin-items`, brand Khilauna) and **Giftkidukan** (store `giftkidukan`) as
approved sellers. Running it again changes nothing.

Their PAN, GSTIN, bank details, login email (`…@seller.invalid`) and PIN code are **demo values**. Replace them
in the admin seller pages before taking real orders: the GSTIN is printed on tax invoices.

## 4. Point the import at the OriginItems database

In `.env`:

```
ORIGINITEMS_DB_HOST=127.0.0.1
ORIGINITEMS_DB_PORT=3306
ORIGINITEMS_DB_DATABASE=u705100774_oi        # the OriginItems database (example name)
ORIGINITEMS_DB_USERNAME=...                   # its database user
ORIGINITEMS_DB_PASSWORD=...
```

On the same Hostinger account, use the OriginItems site's own database login (from its `.env`). The import only
reads it.

Elsewhere (for example on this machine), load just the catalog tables into any MySQL/MariaDB database instead:
`storage/app/imports/originitems/originitems-catalog.sql` holds them without any customer data.

## 5. Photos

The import looks for each photo under `ORIGINITEMS_IMAGE_ROOT/uploads/media/sellers/{seller}/products/` and
downloads any it cannot find from `https://www.originitems.com/public`. Either:

- extract `sellers-download.zip` into `storage/app/imports/originitems/public/uploads/media/sellers/` (the
  default root), or
- on the same Hostinger account, point at the old site's folder:
  `ORIGINITEMS_IMAGE_ROOT=/home/u705100774/domains/originitems.com/public_html/public` (example path: check
  it with `pwd` in that folder)

Then `php artisan optimize` so the new `.env` values apply.

## 6. Dry run, then import

```bash
php artisan catalog-import:run originitems
```

The dry run performs the whole import and then undoes it, and prints what it would create, update or skip and
why. Expect 124 products, about 463 photos, 0 errors, and 8 notes about products whose own HSN differs from
their category's. When it looks right:

```bash
php artisan catalog-import:run originitems --apply
```

## 7. Finish

- Photos are resized and products indexed for search by queued jobs. Run them now instead of waiting for cron:
  `php artisan queue:work --stop-when-empty` (or on shared hosting, wait for the queue cron job).
- In admin: replace the sellers' demo KYC; check the demo HSN **4421** on Name Plates and Pen Stands; review the
  Table Lamps HSN (94051100; six lamps used 94051900 on OriginItems).
- In Admin → Branding, set the marketplace name and logos for this domain (e.g. "Giftkidukan" on
  giftkidukan.com). It is a per-install setting.

## Later

- **Prices or stock changed on OriginItems?** Run step 6 again: products are updated in place.
- **Wrong import?** `php artisan catalog-import:rollback {run id}` deletes everything that run created (the id is
  printed at the end of the import).
- **Changing names or tax data:** edit `config/catalog_import/originitems.php` (brand names, HSN/GST per category,
  QC status, stock cap) and run again.
- **Product titles, descriptions, highlights:** `database/data/originitems-content.php` holds clean text by SKU
  (the source's titles carry internal codes and most have no description). Edit it and run again.
- **Made-to-order products:** a product's `personalisation` in the same file lists what the customer gives (names,
  a date, a photo). Customers fill it in above Add to cart; the seller sees it, with a link to the photo, on the order.
- **Products held back:** the same file's `hidden` list. 53 Giftkidukan lamps ("TABLE LAMPnn…") are held back
  because their photos show a different design than their title (on originitems.com too). A held-back product
  that was imported before is taken off sale (its listing becomes inactive), not deleted; remove its SKU from the
  list, add its clean text, and run again to sell it.
- **Another site:** add a `CatalogSource` class in `app/CatalogImport/Sources/` and a mapping file in
  `config/catalog_import/`; the commands, run log and rollback work the same way.
