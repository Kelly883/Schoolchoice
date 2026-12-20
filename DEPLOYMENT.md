# Schoolchoice Deployment Runbook

Production deployment for the Schoolchoice platform: Laravel 12 API
(`backend/`, PHP 8.3) + Next.js frontend (`frontend/`), PostgreSQL 16,
Redis. Two supported targets:

1. **Render** (managed, `render.yaml` Blueprint) — recommended first deploy.
2. **docker-compose** on a single host (`docker-compose.yml`) — self-hosted.

A Vercel-frontend variant is noted at the end. Nothing in this runbook
has been validated against a live Render account or a Docker daemon
yet; the first real deploy must work through the smoke checklist and
fix any platform-schema surprises it finds.

> **⚠ SECURITY — old super-admin credential in git history.**
> An early version of this repo tracked a `database.sqlite` and a
> seeder with a hardcoded super-admin password. Both were removed from
> the working tree, but they remain in **git history**: anyone who has
> ever cloned the repo can read that password. Before first deploy,
> the owner must decide and record:
>
> 1. Was that credential ever seeded on any deployed/shared database?
>    If yes, treat it as compromised: rotate that admin's password
>    everywhere and audit its use.
> 2. If it was never deployed (local-only seed), the residual risk is
>    someone trying the known password against the new deployment —
>    mitigated by seeding with a fresh `ADMIN_PASSWORD` (below) and
>    never reusing the historical one.
> 3. History purge (`git filter-repo` + force-push + everyone
>    re-clones) is an owner decision with real coordination cost; it
>    does **not** un-leak copies already cloned. Do not rewrite
>    history casually, and never as a substitute for rotation.
>
> Current code has no default admin password: the seeder only creates
> a super admin when `ADMIN_EMAIL`/`ADMIN_PASSWORD` are set in env.

---

## 1. Architecture

```
Browser ──HTTPS──> Frontend (Next.js standalone SSR, :3000)
   │                    │  server-side /api/v1 rewrite (API_BASE_URL, build-time)
   └──HTTPS──> Backend API (nginx + php-fpm, $PORT) ──> PostgreSQL 16
                        │                            └> Redis (cache/queue/
                        │                               sessions; rate limiter is
                        │                               the database, see below)
   Worker (queue:work) ─┤  same backend image, command override
   Scheduler (schedule:work, exactly 1) ─┘

Backend storage/app/
  public/   web-served images via public/storage symlink (storage:link)
  private/  admissions/portal documents — NEVER web-served; only
            delivered through authenticated download endpoints.
            nginx root is public/ and /storage/private/* returns 404.
```

Key properties:

- **One backend image, three roles.** `backend/Dockerfile` builds
  nginx + php-fpm under supervisord (programs run as `www-data`;
  supervisord/entrypoint start as root only to fix volume ownership).
  Worker and scheduler reuse the image with a command override. This
  fits Render's one-container/one-port web service and keeps static
  files in lock-step with the PHP code.
- **Frontend env is mostly build-time.** `NEXT_PUBLIC_*` are inlined
  into the browser bundle and `API_BASE_URL` is baked into the
  `/api/v1` rewrite when the image is built; changing them at
  container runtime does nothing — rebuild/redeploy. The exception is
  `API_URL`: server-side SSR fetches (`src/lib/public-site.ts`) read
  it at **runtime**. If `API_URL` is unset in compose, SSR falls back
  to the browser-facing `NEXT_PUBLIC_API_URL`, cannot reach it from
  inside the container, and the public site renders empty — compose
  therefore sets `API_URL=http://backend:8080/api/v1` as runtime env.
  `NEXT_PUBLIC_SCHOOL_NAME` is both (build arg + runtime env; keep in
  sync).
- **Redis is required in production.** Cache, queue and cookie
  sessions use Redis. Rate limiting deliberately does **not**:
  `CACHE_LIMITER_STORE=database` keeps auth/public limiters working
  (shared, non-Redis) during a Redis outage. The bearer-token API
  sessions live in the database and are unaffected.
- **Migrations run once.** Compose: backend entrypoint
  (`RUN_MIGRATIONS=true`, worker/scheduler wait for backend health).
  Render: backend `preDeployCommand`. Never enable entrypoint
  migrations on more than one instance; the entrypoint also ignores
  `RUN_MIGRATIONS` for non-web commands, so a copied env cannot make
  worker/scheduler race them.
- **`public/storage` symlink is build-time.** `backend/Dockerfile`
  creates `public/storage -> /var/www/html/storage/app/public` in the
  image because `public/` is root-owned/read-only at runtime (running
  `artisan storage:link` as `www-data` there permission-fails and
  crash-looped every role). The entrypoint only checks the link on
  the web role, idempotently and non-fatally; worker/scheduler never
  need it.
- **Queue/scheduler are required, not optional.** Mail
  (verification, password reset, notifications) is **queued** on
  Redis, so the worker is on the critical path for auth flows: if
  the worker is down, verification mail silently piles up and new
  users cannot activate accounts. The scheduler runs
  pruning/maintenance tasks (expired sessions/tokens and similar
  housekeeping) and **dispatches** the stale payment/refund refresh
  sweeps as queued jobs (`app/Jobs/RefreshStalePaymentsJob` /
  `RefreshStaleRefundsJob`, every 30 minutes) for the worker. The
  scheduler deliberately holds **no** gateway/mail/admin secrets, so
  it must never execute gateway calls inline — inline, they silently
  no-op. The worker holds the gateway secrets and runs the sweeps.
  Without the scheduler that data grows unbounded and missed-webhook
  payments/refunds are never reconciled. Run both in every
  production deployment, with exactly **one** scheduler instance,
  ever. Worker command uses `--queue=default --timeout=180`, which
  must match the queue names the backend dispatches to — if a named
  queue is introduced in code, update the worker command in compose
  **and** render.yaml in the same change. Queue `retry_after` is
  240s (`REDIS_QUEUE_RETRY_AFTER`/`DB_QUEUE_RETRY_AFTER`) and **must
  stay greater than the worker `--timeout`** (longest job timeout
  170s), or a still-running job is redelivered and runs concurrently
  with itself. Watch failed jobs (`php artisan queue:failed`) after
  deploys.
- **Health:** backend `GET /api/v1/health` (and `GET /up`, the same
  deep check — not Laravel's bare liveness view), frontend `GET /`.
  Health is deep (database + Redis when configured + rate-limiter
  store probe + storage writable, with per-check detail under
  `checks`): **200 `ok` only when every check passes; any failure is
  503 `degraded`** (never 500, never a degraded 200), so platform
  health checks react to a dead Redis/disk/limiter store, not just
  a dead DB. A broken limiter store (e.g. `CACHE_LIMITER_STORE=
  database` with the cache table missing, or array/null in
  production) is a failed `checks.limiter`, not a healthy 200 while
  throttled auth routes 500. Health is exempt from throttle
  middleware (a Redis/DB-backed limiter would 500 before the check
  runs exactly when it matters) and carries a fail-open
  in-controller limiter instead. Note the compose backend healthcheck and Render
  `healthCheckPath` therefore fail during a Redis outage — that is
  intended: cache/queue/sessions are down, the node is not healthy.

## 2. Environment matrix

Secrets go in the platform secret store (Render `sync: false` prompts,
compose root `.env`), never in git or the image.

### Backend

| Variable | Required prod | Source / notes |
|---|---|---|
| `APP_ENV` | yes | `production` |
| `APP_DEBUG` | yes | `false`. The entrypoint **hard-fails** (container exits) if debug is truthy with `APP_ENV=production` |
| `APP_KEY` | yes | Secret. `php artisan key:generate --show`. Entrypoint refuses to start in production without it. Rotating it invalidates encrypted data/sessions |
| `APP_URL` | yes | Public backend https URL, no trailing slash |
| `FRONTEND_URL` | yes | Exact public frontend origin, no trailing slash. CORS allowlist (single origin), verification/reset email links, payment callback (`/payments/callback`) |
| `LOG_CHANNEL` / `LOG_LEVEL` | yes | `stderr` / `warning` in containers (raise to `info`/`debug` temporarily when diagnosing) |
| `DATABASE_URL` | one of | Render wires this from the Postgres service (`connectionString`). Alternative: `DB_CONNECTION=pgsql` + `DB_HOST/DB_PORT/DB_DATABASE/DB_USERNAME/DB_PASSWORD` (compose) |
| `REDIS_URL` | one of | Render wires this from Key Value. Alternative: `REDIS_HOST/REDIS_PORT/REDIS_PASSWORD` (compose, where `REDIS_PASSWORD` is **required** and wired to `redis-server --requirepass`). `REDIS_CLIENT=phpredis` (extension in image) |
| `CACHE_STORE` | yes | `redis` |
| `CACHE_LIMITER_STORE` | yes | `database` in compose/render (shared, non-Redis; `cache` table is migrated). Rate limiting uses this store, **not** `CACHE_STORE`, so auth/public limiters keep working during a Redis outage instead of 500ing. Unset = `CACHE_STORE`. `file` makes limits per-instance — avoid in production. Health **probes** it: a broken limiter store is `checks.limiter: unavailable` + 503 degraded, even though the health route itself has no throttle middleware |
| `QUEUE_CONNECTION` | yes | `redis` |
| `REDIS_QUEUE_RETRY_AFTER` / `DB_QUEUE_RETRY_AFTER` | no | Default `240`. **Must exceed worker `--timeout=180`** (longest job timeout 170s) or running jobs are redelivered concurrently. Keep compose, render.yaml and `backend/config/queue.php` in sync |
| `SESSION_DRIVER` | yes | `redis`. Do **not** use `database`: the `sessions` table belongs to API bearer sessions |
| `SESSION_SECURE_COOKIE` | yes | `true` behind HTTPS (`false` only for local http compose) |
| `SESSION_IDLE_TIMEOUT_MINUTES` / `SESSION_ABSOLUTE_TIMEOUT_MINUTES` | no | Bearer session timeouts, default 30 / 480 |
| `TRUSTED_PROXIES` | yes | See §2.1. Backend default when unset: deny-all. Render: `*` (edge-proxy-only reachability). Compose: narrow loopback+private-ranges default. Elsewhere: exact proxy IP/CIDR |
| `RUN_MIGRATIONS` | yes | Entrypoint switch, not Laravel. `true` on exactly one compose backend; `false` on Render/worker/scheduler |
| `ADMIN_NAME/ADMIN_EMAIL/ADMIN_PASSWORD` | first seed | Super admin created by `db:seed` only when email+password set (password must satisfy the 10–72 character policy). **Web service only** — worker/scheduler never receive these. **Remove `ADMIN_PASSWORD` from the platform env after first login** and change the password; it must not remain as a standing secret |
| `MAIL_MAILER/HOST/PORT/USERNAME/PASSWORD/ENCRYPTION/FROM_ADDRESS/FROM_NAME` | yes | Real SMTP provider. Verification and password-reset mail must deliver; test before inviting users |
| `PAYSTACK_PUBLIC_KEY/SECRET_KEY` | for payments | Sandbox (`pk_test_/sk_test_`) first, live only after §7 verification. Webhooks are HMAC-SHA512 signed with the secret key — there is no separate webhook secret |
| `FLUTTERWAVE_PUBLIC_KEY/SECRET_KEY` | for payments | Sandbox first |
| `FLUTTERWAVE_WEBHOOK_SECRET_HASH` | for payments | Invent a long random value; set the **same** value as the webhook secret hash in the Flutterwave dashboard (sent verbatim as `verif-hash`) |
| `PAYSTACK_PAYMENT_URL` / `FLUTTERWAVE_PAYMENT_URL` | no | Defaults are the live API bases; only override for testing |
| `REFUNDS_ENABLED` | no | **Default `false` — refunds are gated off.** While off, refund creation (parent + admin), approval, and retry/issuance are refused server-side (403) and the UI hides those entry points; webhooks, refresh, reject, mismatch/reconciliation resolution, system-created excess-refund records, and read-only refund views keep working. Set `true` only after the §7 enablement checklist passes |
| `FILESYSTEM_DISK` | yes | `local`. Private documents use the local `private` disk (`storage/app/private`) |
| `AWS_*` | no | Only if/when storage moves to S3 (see §10; set PRIVATE_DISK_DRIVER/PUBLIC_DISK_DRIVER=s3) |
| `PORT` | platform | Injected by Render; 8080 in compose. nginx listens on it |
| `PHP_FPM_MAX_CHILDREN` (+ `PHP_FPM_START_SERVERS`/`MIN_SPARE`/`MAX_SPARE`) | no | php-fpm pool sizing, defaults 20/4/2/6 in the image. Keep min_spare ≤ start ≤ max_spare ≤ max_children; each child can use up to the php.ini memory limit |
| `IMAGE_TAG` | compose | Immutable image tag (git SHA/date) for deploys you may roll back to; unset = `:latest` (local only) |

### Frontend (build-time except API_URL, PORT, HOSTNAME — API_URL is runtime SSR)

| Variable | Required prod | Source / notes |
|---|---|---|
| `NEXT_PUBLIC_API_URL` | yes | Browser-reachable backend API URL incl. `/api/v1`, https in production. Never a compose service name |
| `NEXT_PUBLIC_APP_URL` | yes | Public frontend URL |
| `API_BASE_URL` | yes | Server-side `/api/v1` rewrite target incl. `/api/v1`, **build-time**. Compose: `http://backend:8080/api/v1`. Render/Vercel: public backend URL (private networking unverified) |
| `API_URL` | yes | Server-side SSR fetch base incl. `/api/v1`, **runtime**. Compose: `http://backend:8080/api/v1`. Render/Vercel: public backend URL. Unset ⇒ SSR falls back to `NEXT_PUBLIC_API_URL` and the public site can render empty |
| `NEXT_PUBLIC_SCHOOL_NAME` | no | School-name fallback before backend settings load. Build arg **and** runtime env; keep both in sync |
| `PORT` / `HOSTNAME` | platform | Standalone server bind; `HOSTNAME=0.0.0.0` |

### Backup variables (`scripts/backup.sh` / `restore.sh`, §9)

| Variable | Notes |
|---|---|
| `BACKUP_DIR` / `BACKUP_HOST_DIR` | Bundle destination (script default `./backups`; compose host dir mounted at `/backups`) |
| `BACKUP_RETENTION_DAYS` | Prune bundles older than N days (default 14; 0 = keep all) |
| `STORAGE_PATH` | storage/app equivalent whose `private/`+`public/` are archived |
| `BACKUP_AGE_RECIPIENT` | Encrypt with age to this public key (requires `age`; missing tool = hard fail). One of this / the gpg file is **required** |
| `BACKUP_GPG_PASSPHRASE_FILE` | Encrypt with gpg symmetric AES256, passphrase from file (requires `gpg`). One of this / the age recipient is **required** |
| `BACKUP_ALLOW_PLAINTEXT` | Explicit opt-out of required encryption (`true` only for an already-encrypted destination; default `false` = backup refuses to run unencrypted) |
| `BACKUP_AGE_IDENTITY_FILE` | Restore only: age private key file |
| `RESTORE_DB` / `RESTORE_STORAGE_PATH` | Restore targets; default scratch (`<db>_restore_test`, `./restore-test-storage`) |

### 2.1 Trusted proxies — why each target differs

`TRUSTED_PROXIES` **must be set explicitly in production** — there
is no safe universal default, so the backend defaults to deny-all
when it is unset. Laravel only honours `X-Forwarded-For/Proto/Host`
from proxies listed in `TRUSTED_PROXIES`; that decides client IP
(rate limiting), `isSecure()`, HSTS and generated URLs. Trusting a
proxy that clients can also reach directly lets them spoof all of
those, while leaving it unset behind a real proxy gives every
request the proxy's IP and scheme.

- **Backend code default (unset): deny-all.** Safe everywhere, but
  behind a proxy you get wrong IPs/schemes until you set it.
- **Render: `*`.** A Render web service is reachable only through
  Render's edge proxy — there is no direct-to-container route — and
  Render does not publish fixed LB IPs to pin. Trusting forwarded
  headers there is standard. Residual risk: if the backend is ever
  exposed via another route that doesn't strip client-supplied
  `X-Forwarded-*`, spoofing becomes possible; then pin exact CIDRs
  or add a header-stripping proxy.
- **Compose: `127.0.0.1,::1,10.0.0.0/8,172.16.0.0/12,192.168.0.0/16`.**
  The backend port is published on loopback only and the frontend
  reaches it over the compose network (private addresses; Docker NAT
  presents host-proxy traffic as the bridge gateway). A direct
  internet client cannot reach the backend to spoof headers. If your
  TLS proxy lives elsewhere, set its exact IP/CIDR instead.
- **Never `*`** on any host where the backend port is directly
  reachable by clients.

## 3. First-deploy sequence (either target)

1. **CI workflow (owner step).** `.github/workflows/ci.yml` exists
   locally but the GitHub App used by the agent cannot push workflow
   files. Commit it once through the GitHub web UI (or a personal
   token push) so CI runs on `main`: backend tests (SQLite full suite
   + money/auth suites on PostgreSQL 16, Redis service, blocking
   `composer audit`), frontend type-check/lint/build + blocking
   `npm audit --audit-level=high`, Playwright Chromium, and Docker
   image builds + `docker compose config` validation + shellcheck.
   Note: `composer audit` is expected to be red until the Laravel
   dependency advisories are resolved by an upgrade — that red is
   the signal working, not a CI bug.
2. **Generate `APP_KEY`** locally (`cd backend && php artisan
   key:generate --show`) and store it as a platform secret. Keep a
   backup in a password manager; losing it breaks encrypted data.
3. **Provision** Postgres 16 + Redis, backend, worker, scheduler,
   frontend with the env matrix above (sandbox payment keys, real SMTP).
4. **Migrate** (Render pre-deploy / compose entrypoint). On a database
   that already has data, read the dedupe warning in §8 first.
5. **Seed the super admin once**, with `ADMIN_EMAIL`/`ADMIN_PASSWORD`
   set: `php artisan db:seed --force` (Render: shell/one-off job on the
   backend service; compose: `docker compose exec backend php artisan
   db:seed --force`). Seeding is idempotent. Then remove
   `ADMIN_PASSWORD` from the platform env and change the password after
   first login.
6. **Confirm the `public/storage` symlink** (created at image build
   time; entrypoint only verifies it on the web role) and that a
   public image loads while `/storage/private/...` 404s.
7. **Mail test:** register a test parent, confirm the verification
   email arrives and the link lands on `FRONTEND_URL/verify-email`;
   test password reset the same way.
8. **Payments sandbox → live** per §7.
9. Run the **smoke checklist** (§11).

## 4. Render deploy

1. Push the repo (including `render.yaml`, Dockerfiles, compose file)
   to GitHub `main`.
2. Render Dashboard → **New → Blueprint** → select the repo. Render
   creates: backend web service (Docker, 10 GB disk at
   `storage/app`), worker, scheduler, frontend web service, Key Value
   (Redis, `noeviction`), Postgres 16 — all `frankfurt`, starter/basic
   plans as placeholders.
3. Fill every `sync: false` secret when prompted (APP_KEY, ADMIN_*,
   MAIL_*, payment sandbox keys, Flutterwave secret hash,
   NEXT_PUBLIC_SCHOOL_NAME). Env groups are split for secret
   minimisation: scheduler gets no mail/payment/admin secrets,
   worker gets mail+payments (queued mail, refund jobs) but no
   ADMIN_*.
4. **Check the assigned hostnames.** If they differ from
   `schoolchoice-backend.onrender.com` /
   `schoolchoice-frontend.onrender.com` (name taken, custom domain),
   update `APP_URL`, `FRONTEND_URL` on the backend group and
   `NEXT_PUBLIC_API_URL`, `NEXT_PUBLIC_APP_URL`, `API_BASE_URL`,
   `API_URL` on the frontend, then redeploy the frontend so the
   build-time values are baked in (`API_URL` is runtime).
5. First deploy runs migrations via `preDeployCommand`
   (`php artisan migrate --force`; paid-plan feature — if your plan
   lacks it, remove it and set `RUN_MIGRATIONS=true` on the backend
   service only).
6. Seed the admin (§3 step 5) via the backend service Shell.
7. Verify the frontend bundle really contains the production API URL
   (open the site, check network calls go to the backend domain, not
   `localhost`). Render is expected to pass env vars as Docker build
   args when declared with `ARG`; this is **unverified** for this
   project — if the bundle points at localhost, the build-arg wiring
   must be fixed before anything else will work.
8. Custom domains + HTTPS: add domains in Render, update the five URL
   env vars above, redeploy frontend, re-check CORS/email links/payment
   callback.

Render limits to know:

- **The disk pins the backend to one instance** and cannot be shared
  with the worker. Queue jobs must not read/write local files (private
  documents) until storage moves to object storage (§10).
- Deploys of a disk-attached service may involve brief downtime;
  verify behaviour on first deploys.
- Free/starter instances sleep or are small; size plans to real load.
- `render.yaml` was written against the documented Blueprint schema
  but has **not** been validated by an actual Render apply. Treat the
  first sync as a test: fix schema errors in the Blueprint, not by
  hand-editing services, so the file stays the source of truth.
- **No backup cron in the Blueprint, deliberately:** a Render cron
  job is a separate service — it cannot attach the backend disk (so
  no `storage/app/private`) and has no durable dump destination.
  Use Render Postgres backups/PITR + disk copy-out (§9), or external
  cron against a self-hosted deployment.

## 5. docker-compose (single host)

```bash
cp .env.compose.example .env
# Fill APP_KEY, POSTGRES_PASSWORD, ADMIN_*, MAIL_*, sandbox payment keys.
docker compose up -d --build
docker compose exec backend php artisan db:seed --force   # first run only
docker compose ps                                          # all healthy?
curl -fsS http://localhost:8000/api/v1/health
```

- Frontend on `:3000`, backend on `127.0.0.1:8000` (**loopback
  only**; override ports with `FRONTEND_PORT`/`BACKEND_PORT`).
  Postgres/Redis publish no ports. Redis requires `REDIS_PASSWORD`
  (wired to `--requirepass`); existing deployments that had
  `REDIS_PASSWORD=null` must set a real value
  (`openssl rand -hex 32`) and recreate redis + backend/worker/
  scheduler, or the backend will fail Redis AUTH.
- Set `IMAGE_TAG` to an immutable tag (git SHA/date) for any deploy
  you may roll back to; worker/scheduler healthchecks are disabled
  (no HTTP listener — the image healthcheck would report them
  unhealthy forever); judge them by logs/queue depth.
- Named volumes `postgres_data`, `redis_data`, `backend_storage`
  persist across `docker compose down` (not `down -v` — that deletes
  the database and all documents).
- **Internet exposure:** put a TLS reverse proxy (Caddy/Traefik/nginx)
  in front, set `APP_URL`/`FRONTEND_URL`/`NEXT_PUBLIC_*` to the public
  https URLs, `SESSION_SECURE_COOKIE=true`, rebuild the frontend
  (`docker compose up -d --build`), and register webhook URLs against
  the public backend domain. Webhooks cannot reach `localhost`.
- Updates: set a new `IMAGE_TAG`, then
  `git pull && docker compose up -d --build` (backend entrypoint
  migrates; worker/scheduler restart on the new image). Rollback =
  previous `IMAGE_TAG` + `docker compose up -d` (no rebuild), subject
  to the migration caveat in §9.
- Logs: `docker compose logs -f backend worker scheduler frontend`
  (Laravel logs to stderr, nginx/php-fpm to stdout/stderr, rotated by
  compose logging config).

## 6. Vercel frontend alternative

The frontend can run on Vercel instead of Render/compose while the
backend stays on Render/compose:

- Import the repo, set **Root Directory** to `frontend/`.
- Env vars (Production): `NEXT_PUBLIC_API_URL`,
  `NEXT_PUBLIC_APP_URL`, `NEXT_PUBLIC_SCHOOL_NAME`, `API_BASE_URL`
  and `API_URL` = public backend URL incl. `/api/v1`. Vercel injects
  them at build time (and `API_URL` is also readable at runtime,
  which is what SSR needs). (`output: 'standalone'` is harmless on
  Vercel.)
- Set backend `FRONTEND_URL` to the Vercel/custom domain exactly, or
  CORS, email links and the payment callback will point at the wrong
  origin.
- Trade-off: two platforms to operate, and server-side rewrites call
  the backend over the public internet. Fine at school scale.

## 7. Payments: sandbox → live

Webhook endpoints (public, signature-verified, rate-limited):

- Paystack: `POST {APP_URL}/api/v1/payments/paystack/webhook`
- Flutterwave: `POST {APP_URL}/api/v1/payments/flutterwave/webhook`
- Browser callback: `{FRONTEND_URL}/payments/callback` (derived from
  `FRONTEND_URL`; no dashboard setting needed beyond allowing the domain)

Sequence:

1. Sandbox/test keys in the platform env; register the two webhook URLs
   in each gateway's **test** dashboard. For Flutterwave set the
   dashboard secret hash to the exact `FLUTTERWAVE_WEBHOOK_SECRET_HASH`
   value.
2. End-to-end sandbox run: parent pays an invoice via each gateway,
   confirm invoice → paid/partial correctly, receipt issued once,
   duplicate webhook delivery does not double-credit, callback page
   shows the truthful result. Then exercise refunds in test mode
   (sandbox environment only: set `REFUNDS_ENABLED=true` there —
   refunds are gated off by default, see below):
   parent requests a partial refund, finance approves it in
   `/admin/refunds`, and the invoice balance reopens exactly once when
   the gateway confirms (webhook or Refresh status); repeat with a
   full refund (invoice back to pending, receipt void). Note:
   Flutterwave refunds need the stored gateway transaction id — a
   payment recorded before refund support shipped may have to be
   refunded from the Flutterwave dashboard and reconciled manually.
3. Only then swap in live keys (+ a fresh Flutterwave secret hash),
   register the same webhook URLs in the live dashboards, restart
   backend+worker, and make one small real payment per gateway,
   refunding it through the gateway dashboard afterwards.
4. Never test with live keys against a database containing real
   invoices you are not prepared to reconcile by hand.

### Refund gate (`REFUNDS_ENABLED`, default off)

Refunds ship **disabled**. The rest of the system (payments,
portals, public site) can deploy and run with the gate off: no new
money can leave through refunds, while gateway webhooks, status
refresh, reject, amount-mismatch and reconciliation resolution,
system-created excess/overpayment refund records, and read-only
refund views keep recording truth for anything already issued.

Enable refunds (`REFUNDS_ENABLED=true` on web + worker, then
restart both) **only** when every item below is done:

- [x] Possible-duplicate composition backlog fixed locally
      (regression suite `PossibleDuplicateCompositionTest`):
      (1) absence sweep never auto-dismisses possible-duplicate
      records (own/sibling refresh, id present processed or
      absent — the flag and delta stay until an admin exit);
      (2) a single retained-evidence overlap (same instant,
      generic note, date-only/truncated stamp — the latter two
      are no longer strong evidence) never silently merges
      distinct money or overrides a differing stable gateway
      reference/note — it flags a possible duplicate, and the
      retained-evidence union cannot widen the collision;
      (3) `adjust_distinct` entries carry a synthetic `no-id:`
      identity plus retained signal evidence, are visible to
      weak-identity search, suspect selection prefers evidence
      overlap over exact amount, and a later gateway id flags
      the correct entry with a delta exit; (4) possible-
      duplicate → failed reconciles the record (pending closes
      truthfully, processed stays flagged with unpoisoned
      delta/merge/distinct exits, a later processed signal
      re-flags the single record). Plus the P2s from the same
      probe (id→no-id symmetric delta/merge presentation,
      server-side `expected_amount` required for merge/dismiss).
- [x] Refund pre-enablement backlog closed locally
      (2026-12-19, regression + re-probe tests in
      `PossibleDuplicateCompositionTest`, suite 432 tests):
      (a) **pair-aware retained evidence** — each sighting's
      strong values are retained as a pair; a note+instant signal
      whose values each appear in the union but were never seen
      together (alpha@T1 + beta@T2 retained, alpha@T2 signalled,
      the former silent equal-amount merge: 15k accounted / 30k
      truth) now flags a possible duplicate, never silently
      merges; exact pairs and stable-ref replays still merge;
      legacy retained sets without pairs flag rather than merge.
      (b) **suspect-scoring penalty** — suspect selection rewards
      overlap and penalizes distinguishing evidence at the same
      weight (stable ref 100 / note 60 / instant 40) plus a
      cross-pair penalty, so a contradicted entry is not chosen
      as suspect and the presented delta does not cut accounted
      money wrongly. (c) **own-refresh present-failed closure** —
      refreshing a processed refund with a pending
      possible-duplicate now polls the gateway list: present-and-
      failed closes the flag truthfully, present-and-processed
      updates it, absence still never auto-dismisses it.
      Adversarial re-probe compositions (cross-pair both
      directions, correction delta, pending→failed→processed
      single-record re-flag, merge/distinct exits, own-refresh
      processed→failed contradiction, equal-amount distinct)
      all land **flagged, never silent**, with an admin exit.
      Gate bypass spot-check: `REFUNDS_ENABLED` defaults false
      in code config, `.env.example`, `render.yaml`, and
      `docker-compose.yml`; creation/approval/retry refuse 403
      server-side while off (`RefundGateTest`).
      **This does not enable refunds:** the sandbox refund run
      and the owner's explicit enablement decision below are
      still required, and this local set still needs CI on the
      exact tree.
- [ ] Sandbox refund run with test keys on both gateways (step 2
      above): partial + full refund, webhook and refresh
      confirmation, invoice reopen/receipt void exactly once,
      Flutterwave refund webhook shape confirmed against the real
      sandbox payload. This requires temporarily enabling the gate
      in the sandbox environment only.
- [ ] CI green on the exact tree being deployed, including the
      Docker build job.
- [ ] Owner's explicit enablement decision after the sandbox
      run above. Closing the local backlog is not that decision;
      `REFUNDS_ENABLED` stays `false` until the owner flips it.

Until then, leave `REFUNDS_ENABLED=false` everywhere (it is the
default in code, `.env.example`, `render.yaml`, and
`docker-compose.yml`). Parents/admins who need money back in the
meantime are handled offline by the school office; do not refund
from the gateway dashboard against a live payment without
reconciling it in the admin Payments page afterwards.

## 8. Migration dedupe warning (000031 / 000032)

Deploying over a database that already contains data created **before**
these migrations can fail, because they add unique indexes. Two
corrections to earlier versions of this warning:

- `000031_harden_payments_schema` **adds** the `payments.idempotency_key`
  column (nullable) in the same migration, so pre-existing rows all
  have `NULL` there and the `(user_id, idempotency_key)` unique index
  **cannot** fail on old data. The real pre-existing-data risks in
  000031 are unique `payments.gateway_reference` and unique
  `receipts.payment_id`.
- `000032_harden_results_schema` adds unique
  `(results.student_id, results.subject_id, results.term_id)`, but
  `term_id` is nullable and PostgreSQL/SQLite treat NULLs as distinct
  in unique indexes: duplicate rows with `term_id IS NULL` will
  **not** block the migration — they will silently survive it and
  remain duplicates. Check for them anyway (query below) and clean
  them up; the index only protects non-null-term rows.

Before the first deploy over existing data, check for duplicates and
resolve them by hand (keep the financially/academically correct row;
do not bulk-delete payment records without reconciling invoices):

```sql
SELECT gateway_reference, count(*) FROM payments
 WHERE gateway_reference IS NOT NULL
 GROUP BY 1 HAVING count(*) > 1;
-- (idempotency_key needs no check: the column is new in 000031, all NULL)
SELECT payment_id, count(*) FROM receipts GROUP BY 1 HAVING count(*) > 1;
SELECT student_id, subject_id, term_id, count(*) FROM results
 WHERE term_id IS NOT NULL
 GROUP BY 1, 2, 3 HAVING count(*) > 1;
-- Will NOT block 000032, but are still duplicates to resolve:
SELECT student_id, subject_id, count(*) FROM results
 WHERE term_id IS NULL
 GROUP BY 1, 2 HAVING count(*) > 1;
```

**Case-duplicate emails.** Login/registration treat email
case-insensitively and a migration adds a case-insensitive unique
index on `users.email`. On a database with existing accounts,
`Ada@x.com` and `ada@x.com` as separate rows will fail that
migration (and are ambiguous accounts even before it). Check before
migrating and merge/resolve duplicates by hand — decide which
account owns the history; do not bulk-delete accounts with payments
or children attached:

```sql
SELECT lower(email) AS email, count(*) FROM users
 GROUP BY 1 HAVING count(*) > 1;
```

A fresh database needs none of this.

## 9. Backup, restore, rollback

Back up **both** the database and `storage/app` (private documents are
not in the database). A DB-only backup loses children's documents.
`scripts/backup.sh` + `scripts/restore.sh` do both as one bundle
(pg_dump custom format + `storage.tar.gz` + manifest with sha256
checksums, written to a temp dir and renamed into place, retention
pruning via `BACKUP_RETENTION_DAYS`). **Encryption is required by
default** (age recipient or gpg passphrase file): with neither set
the backup refuses to run rather than write a plaintext bundle of
the full database + children's documents. The only escape is the
explicit `BACKUP_ALLOW_PLAINTEXT=true` for a destination that is
itself encrypted. `backups/` is gitignored. Restore runs
`pg_restore --single-transaction --exit-on-error`, so a failed
restore rolls back whole. A stale backup lock (dead pid, or no pid
and >6h old) is reclaimed with a warning; a live lock still blocks.

### Automated backup (compose / self-hosted)

```bash
# One-off:
docker compose --profile backup run --rm backup
# Bundles land in ${BACKUP_HOST_DIR:-./backups} on the host.
# Schedule from HOST cron (daily 02:30 example):
#   30 2 * * * cd /path/to/Schoolchoice && docker compose --profile backup run --rm backup >> /var/log/schoolchoice-backup.log 2>&1
```

The backup service reuses the backend image (pg_dump/age/gpg are
installed in it), mounts storage read-only, and is profile-gated so
`docker compose up` never starts it. **Copy bundles off the host**
(object storage / another machine) — a backup on the same disk as
the database is not a backup. Alert on cron failure (non-zero exit);
a silently failing backup job is worse than none.

On a plain host without compose:
`DATABASE_URL=postgres://... STORAGE_PATH=backend/storage/app scripts/backup.sh`.

### Render

There is no backup cron in `render.yaml` (a cron service cannot
attach the backend disk and has no durable destination — see §4).
Instead:

- **Database:** enable Render Postgres backups / point-in-time
  recovery on the plan. That is the primary DB safety net.
- **Disk (`storage/app`):** no automatic backup. Copy it out
  periodically from the backend Shell, e.g.
  `tar czf - -C /var/www/html/storage app` streamed to object
  storage, or move documents to S3 (§10) and rely on bucket
  versioning. Until then, disk loss = document loss; schedule the
  copy-out and test it.
- External cron running `scripts/backup.sh` against Render's
  external database URL can supplement DB backups (requires
  allowlisting the cron host in the database `ipAllowList`, which
  is currently internal-only — weigh that exposure), but it cannot
  reach the disk, so it is DB-only there.

### Restore — scratch by default

`scripts/restore.sh` defaults to a **scratch** database
(`<db>_restore_test`) and scratch storage directory. It refuses to
restore into the live database name or live storage path unless you
pass `--i-understand-this-is-live`. The storage comparison is on
canonicalised paths (symlinks resolved, `.`/`..`/trailing slashes
normalised), so pointing `RESTORE_STORAGE_PATH` at the live path via
a symlink, `live/`, or `live/../live` is refused just like the plain
path — as is any path *inside* the live storage tree. Checksums are
verified before anything is restored; nothing is dropped.

```bash
# Test-restore the latest bundle (safe: scratch targets):
RESTORE_BUNDLE=/backups/schoolchoice-backup-YYYYmmdd-HHMMSS \
  docker compose --profile restore run --rm restore
# Then inspect school_platform_restore_test + /backups/restore-test-storage.
# Do this on a schedule (e.g. monthly) — an untested backup is a hope.
```

Deliberate live restore (maintenance window): stop backend, worker
and scheduler first (queued jobs must not run against a half-restored
database), take a fresh backup of the current state, then:

```bash
RESTORE_DB=school_platform RESTORE_STORAGE_PATH=/storage/app \
  docker compose --profile restore run --rm restore \
  --i-understand-this-is-live /backups/schoolchoice-backup-YYYYmmdd-HHMMSS
docker compose up -d   # restart app services; verify §11 checklist
```

Encrypted bundles: set `BACKUP_AGE_IDENTITY_FILE` (age) or
`BACKUP_GPG_PASSPHRASE_FILE` (gpg) to the key/passphrase file path
inside the restore container (mount it via `BACKUP_HOST_DIR`).

### Rollback

Redeploy the previous image/commit (Render: rollback to previous
deploy; compose: previous `IMAGE_TAG` + `docker compose up -d`).
Migrations are **not** automatically reversed: only roll back across
a migration if its `down()` is safe for live data, otherwise fix
forward. Take a backup immediately before any deploy that includes
migrations over real data. Procedure: (1) announce maintenance,
(2) backup current state, (3) redeploy previous image, (4) if the
bad deploy migrated, decide fix-forward vs restore-from-backup
(restore loses data written since the backup — owner decision),
(5) run §11 smoke, (6) watch health/logs 15 min.

### Admin account recovery

If every super-admin is locked out: on the backend host/shell set
`ADMIN_RECOVERY_PASSWORD` (strong, temporary) in the environment,
run `php artisan admin:recover admin@school.example`, confirm,
then **remove the env var** and rotate the password after login.
The command creates or resets that super-admin, revokes all its
sessions and reset/verify tokens, and audit-logs `admin.recovered`.
Password is read only from env, never a CLI argument.

## 10. Scaling notes

- **Backend > 1 instance** requires shared storage first. The S3 switch
  is implemented: set `PRIVATE_DISK_DRIVER=s3` and/or
  `PUBLIC_DISK_DRIVER=s3` with `AWS_*` (bucket, region, endpoint for
  R2/Spaces/MinIO); private files land under the `private/` prefix
  (visibility private, served only via authenticated downloads),
  public under `public/`. **Before flipping drivers on an existing
  deployment, copy existing `storage/app/private/*` and
  `storage/app/public/*` into the bucket under those prefixes** and
  verify an authenticated document download + a public image, or
  existing files will 404. Until then: one backend instance with a
  disk/volume. Not yet exercised against a real bucket.
- **Worker** scales horizontally once jobs don't touch local files;
  keep exactly **one scheduler**.
- **Redis** already carries cache/queue/sessions, and the rate
  limiter is the shared database store, so those are consistent
  across instances. Watch Redis memory: `noeviction`
  means writes fail rather than evict when full — alert on memory and
  queue depth (`php artisan queue:monitor` / failed jobs table).
- **Postgres:** connection count grows with php-fpm children ×
  instances + workers; add PgBouncer or raise `max_connections` before
  scaling out.
- Frontend is stateless SSR; scale instances freely (rebuild per env
  change).

### Instance sizing (Render starter)

The blueprint keeps every service on the **starter** plan (512 MB
RAM) and tunes for it: backend `PHP_FPM_MAX_CHILDREN=5`
(start 2 / min-spare 1 / max-spare 3), PHP `memory_limit=256M`,
opcache 128 MB. That fits a small school; under sustained load the
symptom is queueing at php-fpm, not OOM. Upgrade path: bump the
**backend** (only) to the standard plan (2 GB; roughly 3x the
starter price — verify current Render pricing before committing)
and raise `PHP_FPM_MAX_CHILDREN` to 12–16. Worker/scheduler/frontend
stay on starter until queue depth / SSR latency says otherwise.
Health reports `version` from `APP_VERSION` (Docker build arg /
Render env, set it to the release tag or SHA per deploy; falls back
to `RENDER_GIT_COMMIT`, then `dev`).

## 10.5 Monitoring & alerting

Built-in hooks (all OFF by default, config-gated): set
`MONITORING_ENABLED=true` + `MONITORING_WEBHOOK_URL` (optional
`MONITORING_WEBHOOK_SECRET` HMAC signing) and unexpected 5xx errors
are reported — redacted (secrets/PII scrubbed), deduped, queued —
to that webhook (point it at Sentry/Better Stack/a chat bridge).
`MONITORING_CLIENT_ERRORS=true` + frontend
`NEXT_PUBLIC_CLIENT_ERROR_REPORTING=true` enables throttled browser
error reports to `POST /api/v1/client-errors`. Health payload
reports `monitoring` configured booleans and `operations`
(queue depth, failed jobs, scheduler heartbeat, disk free %).
None of this is live until the owner sets the env and verifies a
test alert arrives.

External checks: nothing here is live until the owner wires it — these are the
concrete checks to create in an external uptime monitor
(UptimeRobot/Better Stack/Render notifications or equivalent) on
day one; a check that only runs inside the thing it monitors is
not monitoring.

| Check | How | Alert when |
|---|---|---|
| Backend deep health | `GET {APP_URL}/up` (same handler as `/api/v1/health`: DB + Redis + limiter store + storage) every 1–5 min, expect HTTP 200 and `"status":"ok"` | Non-200 for 2 consecutive checks (503 = degraded; the body's `checks` names the failing subsystem) |
| Frontend up | `GET {FRONTEND_URL}/` expect 200 + school name in body | Non-200 / missing keyword, 2 consecutive |
| Queue depth + failed jobs | `php artisan queue:monitor` (or query `jobs`/`failed_jobs` counts) from a scheduled external/cron check; alert channel = email/chat webhook | Failed jobs > 0 new in an hour, or oldest queued job > 15 min (worker down — mail/notifications stop) |
| Backup success | Backup cron wrapper posts success/failure to a dead-man's-switch (e.g. healthchecks.io ping on exit 0 only) | No success ping within 26h of the daily schedule, or any non-zero exit |
| Disk / storage quota | Platform disk-usage alert on the backend disk/volume | > 80% full (uploads + backups fail first) |
| TLS expiry | Monitor's SSL check on frontend + backend domains | < 14 days to expiry |
| Payment webhooks | Gateway dashboards' webhook delivery alerts (Paystack/Flutterwave) | Repeated non-200 deliveries |
| Logs | Platform log drain / compose log shipping; alert on repeated `ERROR` | Error rate spike after a deploy |

After any deploy, watch the health check + logs for the first
15 minutes and confirm `version` in the health body changed to the
new release.

## 11. Post-deploy smoke checklist

- [ ] `GET {APP_URL}/api/v1/health` → 200, `"database":"ok"`
- [ ] Frontend loads over HTTPS; browser network calls hit the real
      API domain (not `localhost`); no CORS errors in console
- [ ] Security headers present on frontend (nosniff, frame options,
      referrer/permissions policy, HSTS over HTTPS) and backend
- [ ] Admin login works; `ADMIN_PASSWORD` removed from platform env
- [ ] Parent registration → verification email arrives → link works →
      login works; password reset round-trip works
- [ ] Public image (gallery/news) loads via `/storage/...`;
      `GET {APP_URL}/storage/private/anything` → 404
- [ ] Document upload + authenticated download works; unauthenticated
      download is refused
- [ ] Worker running (no growing queue; test mail/job processed);
      scheduler running (exactly one)
- [ ] Sandbox payment per gateway (§7) before live keys; webhook
      deliveries show 200 in gateway dashboards
- [ ] `APP_DEBUG=false` confirmed (error page shows no stack trace)
- [ ] Backups configured **with encryption** (age/gpg; cron/profile or Render PITR + disk copy-out)
      and one **scratch restore tested** (§9)
- [ ] Worker processing queued mail (register → verification arrives
      proves it); exactly one scheduler; no growing failed-jobs pile
- [ ] Public site SSR content loads (proves `API_URL` runtime wiring),
      not just the browser-side API calls
- [ ] Logs visible in platform/compose and free of repeated errors

## 12. Troubleshooting

| Symptom | Likely cause |
|---|---|
| Backend container exits: `FATAL: APP_KEY is not set` | Set `APP_KEY` secret (entrypoint fail-fast in production) |
| Backend container exits: `FATAL: APP_DEBUG is enabled...` | Set `APP_DEBUG=false`; debug in production is a hard fail, not a warning |
| Redis `NOAUTH` / backend cannot connect to Redis (compose) | `REDIS_PASSWORD` unset/`null` or mismatched: set a real value in `.env` and recreate redis + backend/worker/scheduler |
| Public site renders empty but API works in browser | `API_URL` runtime env missing/wrong on the frontend (SSR fetch base); compose: `http://backend:8080/api/v1` |
| Verification/reset mail never arrives, SMTP looks right | Worker down or wrong queue: mail is queued — check worker logs, queue depth, failed jobs |
| Frontend calls `localhost:8000` in production | `NEXT_PUBLIC_API_URL` was wrong/missing **at build time**; fix env and redeploy/rebuild frontend |
| CORS errors in browser | `FRONTEND_URL` doesn't exactly match the frontend origin (scheme/host/port, no trailing slash) |
| Email links point to wrong domain | `FRONTEND_URL` wrong; links are built from it |
| Verification/reset mail never arrives | SMTP env wrong or provider blocking; check worker logs and `MAIL_*`; `MAIL_MAILER=log` only writes to logs |
| Health 503 degraded | Read `checks` in the body: `database` → DB unreachable (`DATABASE_URL`/`DB_*`, Postgres status); `redis` → Redis unreachable/auth (cache/queue/sessions down; rate limiting still works via `CACHE_LIMITER_STORE=database`); `storage` → storage path not writable (volume/disk/permissions) |
| Migration fails on unique index | Pre-existing duplicates — §8 |
| Rate limiting resets / inconsistent | `CACHE_LIMITER_STORE` unset with `CACHE_STORE` not shared, or set to `file` with >1 instance. Production: `CACHE_LIMITER_STORE=database` |
| Jobs pile up, mail delayed | Worker down or `QUEUE_CONNECTION` mismatch between backend and worker |
| Uploads fail with 413 | File > 20 MB (php) / 25 MB (nginx) limits in `backend/docker/php.ini` + nginx template |
| Public images 404 | `public/storage` symlink missing (image built before the build-time symlink fix — rebuild) or `storage/app` volume/disk not mounted. Entrypoint warns but does not crash-loop |
| Payment webhook 400/401 | Flutterwave secret hash mismatch, or Paystack secret key changed without updating env; check gateway delivery logs |
| Mixed-content / insecure URL generation | `TRUSTED_PROXIES` not set so Laravel doesn't see `X-Forwarded-Proto: https`; also confirm `APP_URL`/`FRONTEND_URL` are https |
| Config change has no effect | Config is cached at container start; restart/redeploy the service after env changes |
