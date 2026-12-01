# pixelforge

Laravel 13 + Inertia 3 + Vue 3 (Vite 8, Tailwind 4) on PHP 8.4, running in Docker (php-fpm + nginx + node) and driven by `make`.

## Getting started

Requirements: Docker (with Compose v2) and `make`. PHP and Node are **not** needed on the host.

```bash
make setup   # arguments.mk + .env.local, composer install, APP_KEY, SQLite migrations, npm install, start containers
```

Then open <http://localhost:8080> (or whatever `NGINX_PORT` is in `.env.local`).

On macOS you can set `volumeSync=native` in `arguments.mk` to use [docker-sync](https://docker-sync.readthedocs.io/) for faster file access; the default bind mount works everywhere.

## Everyday commands

| Command | What it does |
|---|---|
| `make up` / `make down` | Start / stop the Docker environment |
| `make restart` / `make rebuild` | Restart, or rebuild images and restart |
| `make ps` / `make logs` | Container status / follow logs |
| `make cli` | Shell into the PHP container (`make cli-nodebug` without Xdebug) |
| `make art a="make:model Post -m"` | Run an artisan command |
| `make composer c="require foo/bar"` | Run a Composer command |
| `make npm c="install foo"` | Run an npm command in a one-off node container |
| `make node-cli` | Shell into a one-off node container |
| `make assets` | Production build of the frontend into `public/build` |
| `make test` / `make test filter=Foo` | Run the PHPUnit suite |
| `make cs` | Format PHP with Laravel Pint |
| `make php f=path/to/script.php` | Run a PHP script in the container |

`node_modules` exists twice, because Vite (rolldown) and Tailwind ship OS-specific native binaries:

- **Host:** `./node_modules` (macOS binaries), installed with `npm install` on your machine. Lets you run `npm run build` and gives your IDE the types.
- **Container:** the `pixelforge-node-modules` Docker volume (Linux binaries), used by the Vite dev server and `make npm` / `make assets`.

After changing dependencies (`npm install foo` on the host or `make npm c="install foo"`), run `npm install` on the other side too. `package-lock.json` is shared and works for both.

## Containers

| Service | Image | Notes |
|---|---|---|
| `pixelforge-app` | php-fpm 8.4 (+ Xdebug, Composer) | listens on `9000` inside the compose network |
| `pixelforge-web` | nginx | serves `public/`, published on `${NGINX_PORT}` (default `8080`) |
| `pixelforge-node` | node 26 | runs the Vite dev server with HMR on `${VITE_PORT}` (default `5173`) |

While `pixelforge-node` is running, Vite writes `public/hot` and Laravel's `@vite` loads assets from the dev server. Without it, run `make assets` and Laravel serves the built files from `public/build`.

## Environment

`.env.local` is the local env file (production uses `.env.prod`, see [Deploying](#deploying-ftp-httpsandreyfilippovfreehostingdev)). Docker Compose uses it for ports and Xdebug build args, Laravel reads it as its env file (`bootstrap/app.php` → `loadEnvironmentFrom('.env.local')`), and the node container gets it for Vite. Real environment variables still take precedence, so `phpunit.xml` overrides work as usual in tests.

The database is SQLite (`database/database.sqlite`). Several PHP workers write to it at once, so it runs in WAL mode with `IMMEDIATE` transactions and a 5 s busy timeout (`config/database.php`, `DB_JOURNAL_MODE` / `DB_TRANSACTION_MODE` / `DB_BUSY_TIMEOUT`), and the cache (rate-limiter counters, locks) uses files (`CACHE_STORE=file`) — otherwise concurrent requests failed with "database is locked". Inertia SSR is disabled (`INERTIA_SSR_ENABLED=false`); pages render client-side.

## Inertia

- Routes return pages with `Inertia::render('Welcome', [...props])` (see `routes/web.php`).
- Page components live in `resources/js/pages/*.vue`. The `@inertiajs/vite` plugin resolves them from `createInertiaApp({ pages: './pages' })` in `resources/js/app.js`.
- Shared props (available on every page via `usePage().props`) are defined in `app/Http/Middleware/HandleInertiaRequests.php`.
- The root Blade template is `resources/views/app.blade.php`.

## Authentication

Auth is handled by [Laravel Fortify](https://laravel.com/docs/fortify) (backend routes and actions) with Inertia/Vue pages:

| URL | Page | Notes |
|---|---|---|
| `/login` | `pages/auth/Login.vue` | "Remember me", rate-limited to 5 attempts/min |
| `/register` | `pages/auth/Register.vue` | logic in `app/Actions/Fortify/CreateNewUser.php` |
| `/forgot-password` | `pages/auth/ForgotPassword.vue` | with `MAIL_MAILER=log` the reset link is written to `storage/logs/laravel.log` |
| `/reset-password/{token}` | `pages/auth/ResetPassword.vue` | |
| `/dashboard` | `pages/Dashboard.vue` | requires `auth`; the post-login redirect (`fortify.home`) |
| `POST /logout` | | `<Link href="/logout" method="post" as="button">` |

- Fortify routes → Inertia pages are mapped in `app/Providers/FortifyServiceProvider.php`.
- Enabled features live in `config/fortify.php`. Two-factor auth and passkeys are switched off there because they need extra pages; their migrations are already applied, so turning them on is just a matter of enabling the feature and adding the pages. Email verification is off as well.
- The current user is shared on every page as `usePage().props.auth.user` (`id`, `name`, `email`), and flash messages as `props.flash.status`.
- Feature tests: `tests/Feature/Auth/*`.

## Image generation (`/generate`) — Pixelforge

Images are generated by [Pixelforge](https://pixelforge.promptedit.dev/docs), an asynchronous (simulated) provider: a generation is queued, processed in the background, and its result arrives by webhook or polling.

**Setup** (`.env.local`):

```dotenv
PIXELFORGE_API_KEY=...          # create one per environment in the Pixelforge dashboard
PIXELFORGE_WEBHOOK_SECRET=whsec_...   # that key's webhook signing secret
```

Webhooks need a public URL: point the key's webhook URL at `https://<your-tunnel>/webhooks/pixelforge` (Expose, ngrok, Cloudflare Tunnel). Without it, the page still works: the generations table re-reads the list every 5 s while a generation is pending.

**Form** — signed-in users, `POST /generate`:

| Field | Rules |
|---|---|
| `prompt` | required, max 4,000 characters |
| `size` | `1024x1024` (default), `1536x1024`, `1024x1536` (`App\Enums\ImageSize`) |
| `quality` | `low`, `medium` (default), `high` (`App\Enums\ImageQuality`) |
| `reference_images[]` | optional, up to 4 `http(s)` URLs; empty fields are dropped |
| `idempotency_key` | UUID issued with the form (see below) |

**How it fits together**

| Piece | Where |
|---|---|
| API client: create/get/list generations, pricing, usage; typed results; errors as `PixelforgeException` (branch on `errorCode`) | `app/Services/Pixelforge/PixelforgeClient.php` |
| Retries: 429/503/connection errors, honoring `Retry-After`, max `PIXELFORGE_MAX_ATTEMPTS` (3), never waiting over `PIXELFORGE_MAX_RETRY_DELAY` (5s) | same |
| Webhook signature check (`Pixelforge-Signature`, HMAC-SHA256, 5-min replay window) | `app/Services/Pixelforge/WebhookSignature.php` |
| Exact USD cost from usage × rates, and the max possible cost before running (bcmath, 9 decimals) | `app/Services/Pixelforge/CostCalculator.php` |
| Starting generations, applying webhook updates, listing a user's generations | `app/Services/ImageGenerationManager.php` |
| "Your generations" table under the form: the user's generations **from the `orders` table** (status filter, "Load more" via cursor, refreshes every 5 s while any row is pending) | `GET /generations?status=&cursor=` → `GenerationHistoryController`, `resources/js/components/GenerationsTable.vue` |
| One row per order's generation, **always linked to its order** (`order_id` is required; an order with generations can't be deleted; retries reuse the row, `attempt` counts them), with the same columns as the order: `generation_id`, `status`, `attempt`, `request_data`/`response_data` (that attempt's request and Pixelforge's answer), `hashsum`, `estimated_price`/`real_price`/`user_price`, image, usage, rates, error; plus the form's idempotency UUID and the polling throttle (`last_synced_at`). The order holds the latest attempt and is what the list, balance and duplicate check use | `image_generations` table, `App\Models\ImageGeneration` |
| Webhook endpoint called by Pixelforge: signature-verified, deduplicated by event id, no session/cookies/CSRF, answers `204` | `POST /webhooks/pixelforge` → `PixelforgeWebhookController` |
| Current rates and token rules (`GET /v1/pricing`), cached in the local **file** cache store `pixelforge` (`storage/framework/cache/pixelforge`, `PIXELFORGE_PRICING_TTL`, default 10 min) | `app/Services/Pixelforge/PricingCache.php`, store in `config/cache.php` |
| Pricing as JSON for signed-in users (`503` + `Retry-After` when Pixelforge is down) | `GET /pricing` → `PricingController` |
| `/generate` loads pricing right after the page renders (Inertia deferred prop `pricing`; `null` if unavailable) | `ImageGenerationController::create` |
| Live "Estimated cost: up to $…" on the form (max text + reasoning tokens), exact BigInt math identical to `CostCalculator::maxCost()` | `resources/js/lib/pricing.js` |
| Price check on "Generate": re-reads `GET /v1/pricing` (bypassing the cache), compares it with the cached pricing and with what the page showed, replaces the cache if it changed. If it changed (or couldn't be checked), a popup shows the old vs new estimate with **Discard** / **Continue**; otherwise the generation is sent right away | `POST /pricing/check` → `PricingCheckController`, `PricingCache::refresh()`, `resources/js/components/PriceChangedDialog.vue` |

**Idempotency.** The `Idempotency-Key` sent to Pixelforge is the order id (the same value as `metadata.order_id`), optionally prefixed with `PIXELFORGE_IDEMPOTENCY_PREFIX`. Pixelforge keys are scoped to the whole account and never expire, so give each environment its own prefix (e.g. `prod-`) if they share an account, and keep in mind that resetting the database restarts order ids. Retries of the same submission reuse the order and therefore the key: automatic retries after 429/503/timeouts, double submits, and re-submitting after a timeout (the form keeps its own UUID, `image_generations.idempotency_key`, which the app uses to recognise a re-submit of the same form). A changed request gets a new order and so a new key.

**Listing.** Orders store the generation's data like Pixelforge's generation object (`generation_id` = generation.id from Pixelforge, `generation_status`, `prompt`, `size`, `quality`, `reference_images`, `image_url` + `image_url_expires_at`, `usage`, `rates`, `error_code`/`error_message`, `completed_at`), kept up to date by webhooks. `/generations` serves the list from these columns (newest first, filtered by `generation_status`, cursor = last order id). As a fallback for missed webhooks (e.g. no tunnel locally), unfinished generations are refreshed from `GET /v1/generations/{id}` when the list is requested, at most every 5 s each; the result is written to the order.

**Orders.** Before Pixelforge's create endpoint is called, an `orders` row is inserted for the user, then its `image_generations` row. `orders` is the source of truth for the generations list. **`request_data`** logs the request sent to Pixelforge as `{"headers": {"Idempotency-Key": …}, "body": {prompt, size, quality, reference_images, metadata}}` and **`response_data`** its latest response (the generation object from the create call, then from webhooks/refreshes; or `{http_status, error}` if the call failed). `hashsum` is `hash('xxh3', json_encode(content))` over the request *content* only (`prompt` trimmed, `size`, `quality`, non-empty `reference_images`; not headers/metadata), see `Order::requestContent()` / `Order::hashData()`. The generation is linked to it (`image_generations.order_id`) and the order's id is sent to Pixelforge as `metadata.order_id`. The order also stores `estimated_price` (the maximum cost, `CostCalculator::maxCost()`, at the pricing the user just confirmed) and, once the generation is done, `real_price` (usage × rates from the webhook or the list sync; `0` if it failed, since failed generations aren't billed). Both are integers in micro-units, see Balance. The generations table shows it as "Estimate" next to the actual cost; it's looked up through the local generation → order link (not sent as metadata, which is part of Pixelforge's idempotency check and would make retries fail with 409 if prices changed in between).

**No duplicates.** Before creating an order, the user's orders are checked for the same `hashsum`: if one is `pending`, `submitted` or `completed`, the request is refused ("You've already sent a request with exactly these settings…") and nothing is sent. `rejected` (Pixelforge refused, e.g. busy) and `failed` (generation failed) orders don't block, so those requests can be retried. Retries of the *same* submission (same idempotency key, e.g. after a timeout) reuse their own order. Other users aren't affected. Order status: `pending` → `submitted` → `completed` / `failed` (from webhooks and the list sync), or `rejected`. **Exception:** prompts that are exactly one of Pixelforge's test keywords — `[blocked]`, `[overloaded]`, `[fail]`, `[succeed]`, `[slow]`, `[duplicate]` (surrounding spaces and letter case ignored) — can be sent repeatedly (`ImageGenerationManager::DUPLICATE_ALLOWED_PROMPTS`). A prompt that only *contains* a keyword (e.g. "A cat [fail]") is still checked.

**Retrying.** Failed generations have a **Retry** button in the table (`POST /generations/{order}/retry`, own failed orders only, 10/min). Pixelforge always creates a new generation for a retry (a failed one is final), but locally the *same* order and the same `image_generations` row are reused: the row's `attempt` goes up and it takes the new generation's id and status, so the table row goes back to queued/processing and the button disappears; if it fails again, the button comes back. Every request carries `metadata.attempt`, and updates for an older attempt (e.g. a late webhook for the failed generation) are ignored. Retries use the failed generation's id (`orders.generation_id`) as the Idempotency-Key (the order id would replay the failed generation; each failed generation id is unique); `metadata.order_id` stays the order id. `orders.attempts` counts the attempts. A retry that got no response is resent with the same key. Prices are reset while it runs and set again when it finishes; the estimate is recalculated at current pricing. If Pixelforge refuses the retry, the order stays failed and the reason is shown.

**Rate limits.** Each endpoint has its own per-user counter (named limiters in `AppServiceProvider`): generate 20/min, generations list 30/min, price check 30/min, retry 10/min, top-up 10/min. When one is hit, Inertia requests get a `throttle` form error shown as a popup ("Too many requests. Please wait N seconds…") and JSON requests a `429` with `{error: {code: "too_many_requests", message}}` (`bootstrap/app.php`), never the bare 429 page.

**Status updates** arrive at least once and in any order. Duplicate events are ignored, a generation never moves backwards (e.g. `processing` after `succeeded`), and a webhook that arrives before the create call returned is matched through `metadata.local_id`.

**Testing keywords** in the prompt (from the Pixelforge docs): `[blocked]`, `[overloaded]`, `[fail]`, `[succeed]`, `[slow]`, `[duplicate]`.

**Not done yet:** charging the user's balance, and copying images to our own storage (Pixelforge image URLs expire 24 hours after completion).

Tests: `tests/Feature/ImageGenerationTest.php`, `tests/Feature/Pixelforge/*`, `tests/Unit/Pixelforge/*`.

## Balance

- **Money is stored as integers in micro-units**: the amount × 1,000,000 (`$0.169080` → `169080`, `$10.99` → `10990000`), via `App\Support\Money` (string arithmetic, no floats). Pixelforge prices can have more than 6 decimals (e.g. `$0.0629275`); those are rounded **up** to the next micro-unit (`62928`), so prices are never under-counted. This applies to `transactions.amount`, `orders.estimated_price` and `orders.real_price`.
- Each order has `real_price` (what Pixelforge charges us) and `user_price` (what the user pays: `real_price` + `APP_MARKUP_PERCENT`, default 25%, rounded up to a micro-unit; `Money::withMarkup()`). `user_price` is fixed when the price becomes known, so changing the markup doesn't change past charges. Prices shown to users (form estimate, price-change popup, generations table) include the markup; `real_price` is never sent to the browser.
- A user's balance = **sum of their top-ups (`transactions.amount`) − sum of their generations' user prices (`orders.user_price`)**, exposed as the computed `$user->balance` (micro-units). Unfinished generations don't count until they have a real price. The currency is `APP_CURRENCY` (default `USD`, the currency Pixelforge bills in).
- **A generation needs enough money**: before an order is created (and before a retry), its maximum price (estimate + markup) must fit the user's *available* balance = balance − the maximum prices reserved by their unfinished generations (`User::availableBalance()`). Otherwise nothing is created or sent and the page shows a popup "Not enough balance. Please top-up." with a **Top up** button (retries: `402`). If the price can't be estimated, the generation is refused too (the balance can't be checked).
- The signed-in header (`resources/js/layouts/AppLayout.vue`) shows the balance and a **Top up** button that opens `resources/js/components/TopUpDialog.vue`.
- `POST /balance/top-up` with `amount` (e.g. `10.99` or `10,99`; between 0.01 and 10,000.00, at most 2 decimals, limited to 10 requests/min) records a transaction (`user_id`, `amount` in micro-units, `topped_up_at`). Validation and conversion to cents (string-based, no floats) is in `app/Http/Requests/TopUpBalanceRequest.php`.
- The balance and currency are shared with every page as `auth.user.balance` / `app.currency`. The balance is **displayed rounded down to whole cents** (`formatBalance()`: `$10.748082` → `$10.74`, so it never shows more than the user has); prices use `formatMoney()` (2–6 decimals, so fractions of a cent stay visible). Both are in `resources/js/lib/money.js`; the stored balance stays exact.
- **No payment step yet**: any signed-in user can add funds for free. Before going live, top-ups must happen only after a confirmed payment (payment provider webhook).
- Tests: `tests/Feature/BalanceTopUpTest.php`.

## Deploying (FTP, https://andreyfilippov.freehosting.dev)

`bootstrap/app.php` picks the env file by domain: requests to `andreyfilippov.freehosting.dev` read **`.env.prod`**, everything else (localhost, `*.local`, tunnels, tests, artisan) reads `.env.local`. `.env.prod` is git-ignored; `.env.prod.example` documents it. To add another production domain, add it to the `match` in `bootstrap/app.php`.

There is no shell on the server, so everything is built locally into one zip:

```bash
make release   # → release/pixelforge-<timestamp>.zip (git-ignored; contains .env.prod with secrets)
```

`make release` builds the frontend, then `.docker/release.sh` (in the app container) stages a copy with production `vendor/` (`composer install --no-dev`), `public/build`, `.env.prod`, a **fresh empty** migrated `database/database.sqlite`, empty `storage/` and `bootstrap/cache/`, and zips it as one `pixelforge/` folder. Left out: `.env.local`, `public/hot`, tests, Docker files, `node_modules`, frontend sources, logs, sessions, caches. It also adds a root `.htaccess` that routes everything into `public/` (Apache), as a fallback if the document root can't be set to `public/`.

On the server:

1. PHP **8.3+** with `pdo_sqlite`, `bcmath`, `mbstring`, `openssl`. `composer.json` pins `config.platform.php` to `8.3.0`, so composer only locks packages that run on 8.3 (e.g. Symfony 7.4 LTS instead of 8.x) even though the dev container runs PHP 8.4. Keep the pin while the server is on 8.3.
2. Upload the zip, unzip it, and point the domain's document root to `pixelforge/public/` (with Apache, pointing it at `pixelforge/` also works thanks to the root `.htaccess`; on nginx it must be `public/`).
3. `storage/`, `bootstrap/cache/` and `database/` must be writable by PHP (the zip sets 775/664; SQLite WAL creates `-wal`/`-shm` files next to the database).
4. In Pixelforge, set the webhook URL to `https://andreyfilippov.freehosting.dev/webhooks/pixelforge`.
5. Register a new account on the site (the database is empty).

**Updating** an existing site: upload the new zip but keep the server's `database/database.sqlite` (and `storage/`): unzip everything except those, or the users and orders are replaced by the empty database. Migrations can't run on the server, so a schema change needs the database updated locally (copy it down, `php artisan migrate`, copy it back).

In production the app always serves the built assets, even if `public/hot` was uploaded by mistake.

## Report (`/report`)

Revenue and costs for the whole app, protected by a password instead of a user account: set `REPORT_PASSWORD` in `.env.local` (empty = the page is disabled, 404). The password is checked in constant time, attempts are limited to 5/min per IP, and unlocking lasts for the browser session (**Lock** button ends it).

- **Totals**: generations billed, credit spent (what users were charged, `user_price`), provider costs (what Pixelforge charged, `real_price`), profit.
- **Per day and user**: the same figures per user per day, by the day a generation finished (UTC), paginated (`summary_page`).
- **All generations**: every order with user, prompt, status, size/quality and the three amounts, paginated (`page`).

Code: `app/Http/Controllers/ReportController.php`, `resources/js/pages/Report.vue` / `ReportLogin.vue`, tests in `tests/Feature/ReportTest.php`.

## Opening the app through a tunnel (ngrok, Expose, ...)

```bash
make assets          # build the frontend into public/build (re-run after frontend changes)
ngrok http 8090      # or your NGINX_PORT
```

The Vite dev server (live reload) only works for browsers on this machine (`localhost`, `*.local`, `*.test`, or the `APP_URL` host). Any other host, such as a tunnel URL, gets the built assets from `public/build` (`app/Http/Middleware/UseBuiltAssetsForRemoteHosts.php`). Proxy headers are trusted (`trustProxies` in `bootstrap/app.php`), so redirects and URLs stay on the tunnel's `https://` address.

The tunnel is also what Pixelforge webhooks need: set the API key's webhook URL to `https://<tunnel-host>/webhooks/pixelforge`.

## Xdebug

Xdebug is installed in the local image with `start_with_request=trigger`: add `XDEBUG_TRIGGER=1` as a query param or cookie (or use a browser extension) to start a session. The client host/port/IDE key come from `.env.local` at build time, so run `make rebuild` after changing them.
