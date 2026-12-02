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
| Seller app | phone `9000000001` (the demo store with the most items) |
| Rider app | phone `9000000002` |

The apps sign in with a one-time code. With `SMS_DRIVER=log` it is written to `storage/logs/laravel.log`
("Login OTP for ...").

The demo stores are Origin Items and Giftkidukan, with grocery and household items. Their PAN, GSTIN, bank
details and emails are made up; replace them before going live.

## Checks

```bash
php artisan test --parallel
vendor/bin/phpstan analyse --memory-limit=1G
vendor/bin/pint --test
```
