# Starter catalogue CSV

`starter-products.csv`: popular Indian packaged products for the ready catalogue
(spec: `docs/prompts/catalogue-templates.md`, chunk T2). One row per pack size. Opens in Excel or Google Sheets.
Rebuild it with `node docs/catalogue/make-starter-csv.js` after editing the list in that script.

## Columns

| Column | Filled? | What to do |
|---|---|---|
| category, sub_category | Yes | Where it shows in the app. Change freely |
| product_type | Yes | The admin product type (decides the form fields, HSN and GST) |
| product_type_exists | Yes | `no - create first`: create this product type in admin (with its HSN and GST from your CA) before importing |
| brand, product_name | Yes | Check against the pack |
| size_label, net_quantity, unit | Yes | **Common sizes only. Brands change grammage often: check each against the real pack** |
| food_mark | Mostly | `veg` / `non_veg` / `egg`. Empty with "Check the veg mark" = confirm from the pack. **Confirm every mark from the pack before approving** |
| barcode | **Empty** | Scan it from the real pack. Never type a guessed number |
| mrp | **Empty** | Optional: today's printed MRP. Each store sets its own price and MRP when it lists the product |
| image_url | **Empty** | Your own photo: a link, or the photo's file name if you upload a folder of photos |
| image_source | **Empty** | Who took it, e.g. "WaahShop team". If you ever use an Open Food Facts photo, write "Open Food Facts (CC BY-SA)" so the app can credit it |
| open_food_facts_search | Yes | A search link in the free Open Food Facts database: handy to find the barcode and check details. Not every product is there |
| notes | Some | Reminders for the team |

## Not included, on purpose

- **Barcodes**: made-up codes would match the wrong products when a seller scans.
- **MRPs**: they change, and each store sets its own.
- **Photos copied from other apps or brand websites**: copyrighted. Use your own photos.

## New product types to create in admin first

Chocolates & Sweets, Tea, Coffee & Health Drinks, Instant Food & Breakfast, Salt, Sugar & Spices,
Sauces & Spreads, Personal Care. Get the HSN code and GST rate for each from your CA.
