# Backend (Laravel)

The API for the customer, seller and rider apps, and the admin and seller web panels.

## Local setup

```bash
composer install
cp .env.example .env        # APP_NAME is the shop's name until it is changed in Admin -> Branding
php artisan key:generate
php artisan migrate:fresh --seed
php artisan serve
```

`migrate:fresh` deletes everything in the database first. The schema is twelve migrations, one per area
(`database/migrations/2026_01_01_0000NN_create_*_tables.php`).

## Demo logins (local only)

`DatabaseSeeder` adds these only when `APP_ENV=local`.

| Where | Login |
| --- | --- |
| Admin panel (`/admin`) | `admin@example.com` / `password` |
| Customer app | phone `9000000003` |
| Seller app | phone `9000000001` (Origin Items in Faridabad) |
| Rider app | phone `9000000002` |

The apps sign in with a one-time code. With `SMS_DRIVER=log` it is written to `storage/logs/laravel.log`
("Login OTP for ...").

The demo stores are Origin Items and Giftkidukan, with grocery and household items. Their PAN, GSTIN, bank
details and emails are made up; replace them before going live.

For local backend checkout, call `GET /api/v1/customer/serviceability` near Faridabad (28.4089, 77.3178)
or Noida (28.5355, 77.3910). Use the returned store ID as `X-Store-Id` on catalogue and cart requests.
`GET /api/v1/customer/stores/nearby` with the same coordinates lists every open store that delivers there,
nearest first, for switching stores.
Use the same coordinates on the saved checkout address. Demo stores deliver within 50 km (all of Delhi NCR) and accept orders
from 06:00 to 01:00 India time. Guest carts also require `X-Device-Id`.

Riders: `9000000002` is a platform-pool rider and `9000000004` is Giftkidukan's own rider. The demo stores use the
platform pool; set a store to "Own riders" in its settings to send its new orders to the merchant's riders only.
Shadowfax stores hand packed orders to Shadowfax when `SHADOWFAX_ENABLED=true` (`SHADOWFAX_MODE=simulate` makes a
local tracking ID; live dispatch waits for a real adapter). Their jobs never appear in a rider queue.

Maps: address from the pin and address search use Ola Maps. Set `OLA_MAPS_API_KEY` (key from
https://maps.olakrutrim.com; first 100K calls a month per API are free). Answers are cached to save paid calls. Without
a key the `/geo` endpoints answer 503 `maps_unavailable`: the customer app then uses the phone's geocoder or, in catalogue
preview, the demo places. `MAPS_DRIVER` picks the provider (only `ola` today; add a class in `app/Geo/Providers`).

## Checks

```bash
php artisan test --parallel
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
```
