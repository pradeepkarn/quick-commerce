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

## Delivery

Sprynt delivers with its own riders (rider app) and, later, Shadowfax. There are no courier accounts.

## Before moving khilauna.com here

1. Upgrade the AWS account to the Paid plan.
2. Fill in the live settings in `.env` (Brevo, Razorpay, AI), set `APP_URL=https://khilauna.com` and remove
   `SEO_INDEXING=false`.
3. Lower the DNS TTL, then point the `A` record for `khilauna.com` and `www` to 52.66.175.76 and delete any `AAAA`
   record pointing at Hostinger. Leave MX, SPF, DKIM and DMARC alone: email stays with Hostinger and Brevo.
4. Run `sudo certbot --nginx -d khilauna.com -d www.khilauna.com`.
