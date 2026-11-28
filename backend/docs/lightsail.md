---
title: Lightsail server
verified: 38ce141
---

# Lightsail server (AWS, Mumbai)

The shop runs on an AWS Lightsail server in Mumbai, set up 2026-11-08 to replace Hostinger shared hosting. Since
2026-11-09 it serves **https://www.khilauna.com** (`APP_URL`; the owner wants the www address). `khilauna.com`,
`new.khilauna.com` and the bare IP redirect there (the `if ($host != "www.khilauna.com")` block in the Nginx site, and
the port 80 block). One Let's Encrypt certificate
covers all three names and renews itself. DNS stays at Hostinger: `@` and `www` are A records to 52.66.175.76; email
(MX, SPF, Brevo, DKIM) still points to Hostinger mail. Search engines stay blocked (`SEO_INDEXING=false`) until launch.

## The server

| | |
|---|---|
| AWS account | 200073778495 (Free plan with credits until May 2027: **upgrade to the Paid plan before go-live**) |
| Instance | `khilauna-web`, Lightsail `small_3_1` ($12/month): 2 vCPU, 2 GB RAM + 2 GB swap, 60 GB disk, `ap-south-1a` |
| Static IP | `khilauna-ip` = **52.66.175.76** |
| Firewall | 22 (SSH), 80, 443 only |
| Backups | Lightsail automatic snapshot daily at 21:00 UTC (02:30 IST) |
| Budget | `khilauna-monthly`, $20/month before credits; emails at 80% actual and 100% forecast |
| OS | Ubuntu 24.04 LTS, automatic security updates, time zone Asia/Kolkata |
| Software | Nginx 1.24, PHP 8.3 FPM, **MariaDB 12.3 LTS** (MariaDB's own repository; vector search works), Composer, Supervisor, Certbot |

No Node on the server: `public/build` is still built locally and committed (`npm run build`).

## Where things are

| What | Where |
|---|---|
| Site | `/var/www/khilauna` (git clone; runs the `production` branch), owner `ubuntu`, group `www-data` |
| Settings | `/var/www/khilauna/.env` (database password, keys; never committed) |
| Database | MariaDB database and user `khilauna` on localhost |
| Web server | `/etc/nginx/sites-available/khilauna`; HTTPS by Certbot, renewed automatically (`certbot.timer`) |
| Queue worker | Supervisor program `khilauna-queue` (`queue:work`, restarted on every deploy) |
| Video worker | Supervisor program `khilauna-queue-videos` (`queue:work database_videos --queue=videos --timeout=900`); `.env` has `PRODUCT_VIDEO_QUEUE_CONNECTION=database_videos` |
| phpMyAdmin | Ubuntu package 5.2.1 at **https://www.khilauna.com/khldb/** (`/etc/nginx/snippets/khldb.conf`, included by the site). A browser login (user `khldb`, password in `/home/ubuntu/khldb-login.txt`, hash in `/etc/nginx/khldb.htpasswd`) comes first, then phpMyAdmin's own login with `DB_USERNAME` / `DB_PASSWORD` from `.env`; root may not log in (`/etc/phpmyadmin/conf.d/khilauna.php`). Rate limited (`conf.d/khldb-ratelimit.conf`), and fail2ban blocks an address for an hour after 5 wrong browser logins. Also on 127.0.0.1:8081 for an SSH tunnel. To take it offline: remove the `include snippets/khldb.conf;` line and reload Nginx |
| AI worker | Supervisor program `khilauna-queue-ai` (`queue:work database_videos --queue=ai --tries=1 --timeout=200`), log `storage/logs/queue-ai.log`. "Write with AI" (products) and AI blog drafts run there (`.env` `AI_QUEUE_CONNECTION=database_videos`, `AI_QUEUE=ai`, `AI_BACKGROUND_TIMEOUT=150`): the provider gets 150 s, the page shows progress and waits up to 210 s. Jobs the page no longer waits for, or that start too late, end without calling AI. Every AI answer is saved in `ai_requests.response`; one that never reached anyone (`delivered_at` empty) answers the same question again for free (status `reused`) |
| ffmpeg | `ffmpeg` and `ffprobe` 6.1 from Ubuntu, for product videos (docs/prompts/product-videos.md) |
| Upload limits | PHP `upload_max_filesize` 110M, `post_max_size` 120M, `max_input_time` 900 (`/etc/php/8.3/fpm/conf.d/90-khilauna.ini`); Nginx `client_max_body_size` 120M |
| Scheduler | Supervisor program `khilauna-scheduler` (`php artisan schedule:work` as `www-data`), since 2026-11-09; every task run is logged in `storage/logs/scheduler.log`. It replaced the old `/etc/cron.d/khilauna-scheduler` timer (kept as `/root/khilauna-scheduler.cron.disabled`); never run both, or tasks run twice. Check: `sudo supervisorctl status`, `php artisan schedule:list`, and Admin → Payment Settings shows the heartbeat |
| Logs | `storage/logs/` (daily Laravel logs, `queue-worker.log`, `deploy.log`) |

## Deploys

Push to `master`. Only tested code reaches the site:

```mermaid
flowchart LR
    push[push to master] --> ci[GitHub Actions: tests job runs composer ci:check]
    ci -- passes --> rel[release job moves the production branch to that commit]
    ci -- fails --> stop[nothing deploys]
    rel --> server[server sees production moved within a minute and deploys it]
```

- The `release` job in `.github/workflows/tests.yml` only fast-forwards `production`, so a slow older run can never
  roll the site back. It uses GitHub's built-in token; GitHub holds no key to the server.
- A deploy therefore takes about the length of the test run (around 5 minutes) plus one minute.
- Never push to `production` by hand, except to roll back on purpose (see below).

`/usr/local/bin/khilauna-deploy` runs every minute from `/etc/cron.d/khilauna-deploy` (as `ubuntu`, which must stay
in the `www-data` group to write the log) and does nothing unless `origin/production` moved. When it did, it:

1. resets the code to the new commit (the server reads GitHub with a read-only deploy key),
2. runs `composer install --no-dev` if `composer.lock` changed,
3. runs `migrate --force`, `permissions:sync`, `optimize`, `queue:restart`, and reloads PHP-FPM.

Every deploy also runs `chmod -R ug+rwX storage bootstrap/cache`, so the web server (`www-data`) and the deploy user
(`ubuntu`, in the `www-data` group) can both use every storage folder; `config/filesystems.php` creates new folders and
files group-usable too. (A folder left owner-only, `drwxrw----`, broke photo uploads on 2026-11-09 with "Is a
directory".)

Each run is written to `storage/logs/deploy.log`. If a step fails, the log says which one and the rest stop.
To redeploy the current commit by hand: `khilauna-deploy --force`. To roll back, push an older commit to
production on purpose: `git push --force origin <commit>:production`, then fix `master`; the next green push to
`master` moves `production` forward again.

Unlike Hostinger, migrations run on their own: a migration that fails on MariaDB will show in `deploy.log`.
A red test run holds the deploy back: check the Actions tab on GitHub when a push does not show up on the site.

## Signing in

- **Server:** `ssh -i ~/.ssh/khilauna_lightsail ubuntu@52.66.175.76` (key on the owner's PC only).
- **AWS CLI on the owner's PC:** profile `khilauna-prod` (`aws login --profile khilauna-prod`).

## Data

The database and `storage/app` were copied from the local SQLite catalogue on 2026-11-08. Encrypted seller fields
were re-encrypted with the server's own `APP_KEY`; the server does not use the local key.

## Couriers: two Ekart accounts, Shiprocket off

Shipping uses Ekart (`SHIPPING_CARRIER_DEFAULT=ekart`) with two Ekart logins on different price plans. Every package is
booked on the account that costs less for it:

| Account (`.env` prefix) | Plan | Usually cheaper for |
|---|---|---|
| `EKART_FLAT_*` | ₹90 up to 2 kg anywhere, +₹35 per extra kg, no COD or RTO charge | over 1 kg outside the city, COD, North East / J&K |
| `EKART_TIERED_*` | by zone: first 500 g ₹28–71, each extra 500 g ₹25–64; COD ₹30 or 2%; RTO charged again | light prepaid parcels, same city or region |

- The price is worked out from the chargeable weight (the larger of actual weight and L×W×H/5000 kg), the delivery
  zone and the payment mode. Zones come from PIN codes and are close to, not exactly, Ekart's own zone list.
  Prices are in `config/shipping.php` (`ekart_accounts`); change them there if Ekart's plan changes.
- `.env` on the server, one block per account:
  `EKART_FLAT_CLIENT_ID`, `EKART_FLAT_USERNAME`, `EKART_FLAT_PASSWORD` (and `EKART_FLAT_WEBHOOK_SECRET` if webhooks
  are set up), the same with `EKART_TIERED_`. Leave the old single `EKART_CLIENT_ID` empty.
  An account with an empty client ID is not used for new packages.
- `EKART_ACCOUNT_MODE=cheapest` (default); `flat` or `tiered` books everything on that one account.
- Optional: `SHIPPING_EXPECTED_RTO_PERCENT_COD` (e.g. `20`) adds the expected cost of returned COD parcels, which
  tips COD parcels towards the flat plan (no RTO charge).
- Each shipment remembers its account (`ekart:flat` / `ekart:tiered` in Admin → Shipments); tracking, labels,
  cancellations and returns go to that account. Sellers and customers just see "Ekart".
- Seller pickup addresses are registered on each account: Admin → Sellers → a seller → **Pickup & Courier** shows
  the address, its status on each account (registered, waiting for OTP, failed with the courier's reason), every
  warehouse recorded for the seller, and **Check on courier** lists what Ekart has on file. Register there (one
  account or all; the contact phone can be corrected first). Booking also registers it the first time, and Admin →
  Shipping Settings → sync warehouses does all sellers. Sellers cannot register addresses themselves. Admin → Shipping Settings shows both accounts with sample prices; "Test Carrier API Connection"
  checks both logins.
- A rejected login (wrong client ID, username or password) is not retried; logins on that account pause for 30
  minutes so repeated attempts can't get the server's IP blocked. Fixing the password, or Test Connection, lifts it.
- **Sellers never call a courier API.** "Ready to ship" only sends the box (weight, size, pickup date) and shows
  "waiting for the Khilauna team". Admin → Shipments → **To book** lists these; each shows what every Ekart account
  would charge (freight, COD fee, expected RTO), with the cheapest picked. Choose an account and **Book with
  courier**: only then is Ekart called, the label saved for the seller and the order marked Shipped. A failed booking
  stays on the list with its error for a retry. Sellers can withdraw a request before it is booked, but cancelling
  a booked package and fetching labels from Ekart are admin-only.
  `SHIPPING_SELLER_DIRECT_BOOKING=true` lets sellers book the cheapest account themselves instead.
- **Ekart bulk upload (when booking through the API is not available):** Admin → Shipments shows "Ekart bulk upload"
  with a **Download CSV** button per account, in Ekart's Bulk Order Template columns, for the packages waiting to be
  booked on that account (one row per order line; Order_id = order number-seller id). Upload it in that account's
  Ekart panel and pick the pickup address, weight and box there. Then on each shipment page enter the AWB under
  **Booked in Ekart panel** and Save: the order is marked Shipped with that AWB (no courier call); print the label
  from the Ekart panel. COD packages whose lines do not add up to the amount due are listed to correct in Ekart.
- Shiprocket is off: `SHIPROCKET_EMAIL` and `SHIPROCKET_PASSWORD` empty. Its code stays for any old Shiprocket
  shipments.

After editing `.env`: `cd /var/www/khilauna && php artisan optimize && sudo supervisorctl restart all`.

## Before moving khilauna.com here

1. Upgrade the AWS account to the Paid plan.
2. Fill in the live settings in `.env` (Brevo, Razorpay, AI), set `APP_URL=https://khilauna.com` and remove
   `SEO_INDEXING=false`.
3. Lower the DNS TTL, then point the `A` record for `khilauna.com` and `www` to 52.66.175.76 and delete any `AAAA`
   record pointing at Hostinger. Leave MX, SPF, DKIM and DMARC alone: email stays with Hostinger and Brevo.
4. Run `sudo certbot --nginx -d khilauna.com -d www.khilauna.com`.
