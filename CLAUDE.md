# WaahShop (Sprynt) – notes for Claude

Quick-commerce monorepo:

- **Expo apps:** `apps/customer`, `apps/seller`, `apps/rider`.
- **Shared packages:** `packages/{types,api,brand,ui}`.
- **Backend:** Laravel 13 in `backend/`.
- **Live site:** `main` is live at app.waahshop.com. The owner deploys with `sudo bash deploy/update.sh`.

## Rules

- **Khilauna is a separate project.** Never change it; work only in this repo.
- **Commits:** commit or push only when the owner says so.
- **Secrets:** don't read `.env` files. API keys never go in chat or in the apps; they live only in the server `.env`.
- **Formatting:** don't run Prettier on existing app files. Keep each file's quotes and CRLF line endings.
- **Testing:** test locally, never against live. `.claude/launch.json` has two dev servers:
  - `backend` on port 8000;
  - `customer-web-local` on 8082 and `seller-web-local` on 8084. They use `scripts/run-expo-local.js`, which ignores the app `.env` files (those point at live) and turns mock data off.
- **Design:** original. Don't copy Blinkit, Zepto or Instamart.
- **Answers to the owner:** plain, short, tables. Be honest about what was and wasn't tested, especially on a real phone.

## Checks

- **Backend** (from `backend/`):
  1. Delete `bootstrap/cache/config.php`.
  2. Run `composer ci:check` (Pint, PHPStan level 7 at 0 errors, Pest).
- **Apps:** `npx tsc --noEmit` in each app you touch, and in all three if you change `packages/ui` or `packages/brand`. Run `npx vitest run` in `packages/api`.
- **Typed contract:** a changed or new endpoint needs all of these:
  - its types in `packages/types/src`;
  - `packages/types/src/endpoints.ts`;
  - `packages/api/src/meta.ts`;
  - a mock in `packages/api/src/mock/handlers.ts`, plus the endpoint count in `packages/api/test/mock-flow.test.ts`.
- **Architecture:** `App\Catalog` must not use `App\Content`, and `App\Content` must not use catalog models. Go through a contract in `App\Catalog\Contracts` (see `tests/Feature/Content/ContentArchitectureTest.php`).

## Admin CSS is committed: rebuild it yourself

The admin panel's compiled assets (`backend/public/build`) are committed to git, and `deploy/update.sh` does **not** build them. After any admin Blade change that adds Tailwind classes:

1. Run `npm run build` in `backend/`.
2. Commit `public/build` with the change.

Otherwise the page passes its tests but looks broken on live. Live once served a stale build from cleanup chunk 2a until commit f62383c.

## Handover prompts

Chunk plans for other agents are in `docs/prompts/`. Usual flow:

1. Another agent builds a chunk.
2. Claude checks it: runs the checks and tests locally in the browser.
3. Claude fixes what's found.
4. The owner says when to commit, push and deploy.
