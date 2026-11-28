# Words used in these docs

Plain explanations of words you will meet in the code and in these pages.

## The shop

| Word | Meaning |
|---|---|
| **Product** | A thing that can be sold, like "Moon Lamp". Shared by all sellers who sell it. Table `products`. |
| **Variant** | One version of a product, like "Moon Lamp, 15 cm, warm white". Table `product_variants`. |
| **UPID** | The unique code of a variant, used in links. Different on every install of the shop. |
| **Listing** | One seller's offer for one variant: their price, stock and SKU. Table `listings`. |
| **Buy box** | When several sellers list the same variant, the one shown first on the product page. |
| **Vertical** | The type of product within a category, like "Action Figures". It sets the HSN code, GST rate and which details a product needs. |
| **Declarations** | Facts the law asks sellers to show: country of origin, manufacturer, importer, consumer care. |
| **Order** | Everything a customer bought in one checkout. Table `orders`. |
| **Seller order** | The part of an order one seller ships, as one package. An order with items from two sellers has two seller orders. Table `seller_orders`. |
| **Order item** | One line in a seller order, with the price and tax at the time of the order. Table `order_items`. |
| **COD** | Cash on delivery: the customer pays the courier. |
| **Settlement** | What the marketplace owes a seller for a delivered seller order, after fees. |
| **Payout** | The bank transfer that pays sellers their settlements, made weekly. |
| **RTO** | Return to origin: a package the courier brings back to the seller because it could not be delivered. |

## The code

| Word | Meaning |
|---|---|
| **Module** | A folder under `app/` that owns one area of the shop, like `app/Orders` or `app/Payments`. |
| **Service** | A class that does the real work for a module, like `OrderService`. Pages and commands call services. |
| **Contract** | A PHP interface one module offers others: "you may ask me these things". Others depend on the interface, not the class, so the inside can change. |
| **Service provider** | The class that sets a module up when the app starts: which class answers which contract, which routes and commands exist. Listed in `bootstrap/providers.php`. |
| **DTO** | "Data transfer object": a small read-only class that carries data between parts of the code, like `PaymentOptionDto`. |
| **Event / listener** | One part of the code announces "this happened" (event); others react (listeners). |
| **Livewire component** | A page or part of a page whose buttons run PHP on the server without a full reload. Here they are single files with ⚡ in the name. |
| **Migration** | A file that changes the database (adds a table or column). They run in date order with `php artisan migrate`. |
| **Model** | A PHP class for one database table, like `Order`. |
| **ULID** | A text id 26 characters long, sortable by time. Orders, payments and refunds use them instead of numbers. |
| **Paise** | Money is stored as whole paise: `149900` is ₹1,499. |
| **Webhook** | A message an outside service (Razorpay, Shiprocket) sends to our site when something happens, like "payment received". |
| **Scheduler / cron** | Jobs that run on a timer, listed in `routes/console.php`. The server must run `php artisan schedule:run` every minute. |
| **Pest** | The testing tool. Tests are in `tests/`. |
| **PHPStan** | A tool that reads the code and finds type mistakes without running it. Kept at 0 errors. |
| **Pint** | A tool that formats the code in the project's style. |
| **`composer ci:check`** | Runs Pint, PHPStan and all tests, the same as the automatic check on GitHub. |

## Where it runs

| Word | Meaning |
|---|---|
| **Local** | Your PC: `http://khilauna.test`, SQLite database. |
| **Staging** | `staging.khilauna.com` on Hostinger: a test copy of the live site with MariaDB. It pulls new code itself; migrations are run by hand. |
| **Live / production** | `khilauna.com` (not launched yet). |
