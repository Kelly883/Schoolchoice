# School Digital Platform

A school digital platform in active development: public website, online
admissions, parent portal, admin portal, teacher portal, student portal,
assignments/submissions, and payments
(including refunds).

> **Status: feature-complete, final-audit set pushed to remote
> main (`afd4d95`, local `17c1ff8` same tree); PRD-closure pass
> (refund pre-enablement backlog + re-probe, perf/a11y evidence,
> Playwright 12-journey specs) local-only pending owner review;
> not yet deployed. Backend suite 432 tests / 4008 assertions;
> frontend lint/type/build clean; Playwright 166 tests listed,
> not run (no Chromium in the dev VM).** Foundation/auth, payments + refunds,
> admin/parent/teacher/student portals, assignments (teacher publish/grade,
student submit, parent read-only; `assignments_enabled` settings toggle,
default on), public content, and deploy
> configuration (Docker, Compose, Render blueprint, backup/restore
> scripts) are built and test-covered. An independent
> production-readiness audit found P0/P1 issues (modal focus trap,
> admissions data loss, applicant documents, upload timeouts,
> notifications, tracking credentials in query strings, refund
> maker-checker, authenticated-upload abuse bounds, student-account
> linking, backup encryption, container sizing) — fixes are built
> and test-covered locally but **not yet pushed**, and this is
> **not** production-ready yet.
> Before live use: push the audit fixes + CI workflow, run the gateway sandbox
> flows with test keys, set production secrets/mail, replace template
> legal text and demo content with the school's own, resolve the
> git-history credential decision (DEPLOYMENT.md), and complete a
> first real deployment. See "Phase status" below.
>
> **Refunds are gated off by default** (`REFUNDS_ENABLED=false`):
> refund creation/approval/retry are refused server-side and hidden
> in the UI, while webhooks, reconciliation, and read-only refund
> views keep working. The local pre-enablement backlog
> (pair-aware evidence, suspect-scoring penalty, own-refresh
> failed closure, adversarial re-probe) is closed; enable only
> after the DEPLOYMENT.md §7 sandbox refund run + CI + owner's
> explicit enablement decision.

## Architecture

- **Frontend**: Next.js 16 (App Router) + TypeScript + Tailwind CSS
- **Backend**: Laravel 12 (API-only) + PHP 8.3
- **Database**: PostgreSQL 16 (production) / SQLite (local development)
- **Auth**: custom bearer-token sessions (hashed at rest, idle + absolute
  timeouts), email verification and password reset via mailed token links
- **Payments**: Paystack + Flutterwave, server-derived amounts, verified
  webhooks, transactional invoice reconciliation, and refunds
  (parent request → finance approval → gateway refund → exactly-once
  accounting). Sandbox verification with test keys is required before
  live money.

## Project Structure

```
Schoolchoice/
├── frontend/          # Next.js App Router
│   └── src/
│       ├── app/       # Routes (public, auth, admissions, parent, admin, teacher, student)
│       ├── features/  # Feature-folder modules
│       ├── lib/       # API client, auth context, utilities
│       └── components/
├── backend/           # Laravel API
│   ├── app/Features/  # Feature-folder architecture (Auth, Admissions, …)
│   ├── database/      # Migrations, seeders, factories
│   └── tests/         # PHPUnit feature tests
└── .github/workflows/ # CI (backend on PostgreSQL 16, frontend checks)
```

## Getting Started

### Prerequisites

- Node.js 22+
- PHP 8.3+ with `pdo_pgsql` (and/or `pdo_sqlite`)
- Composer
- PostgreSQL 16 (or SQLite for local development)

### Backend Setup

```bash
cd backend
composer install
cp .env.example .env
php artisan key:generate
# Edit .env: database credentials, FRONTEND_URL, mail settings, and
# ADMIN_EMAIL / ADMIN_PASSWORD if you want the seeder to create the
# first super-admin (no admin is created without them — there is no
# default password; ADMIN_PASSWORD must satisfy the 10-72 character
# password policy).
php artisan migrate --seed
php artisan serve
# Also required (separate terminals/processes): mail is queued and
# pruning/maintenance is scheduled, so auth flows stall without them.
php artisan queue:work
php artisan schedule:work
```

Seeders are idempotent; running `php artisan db:seed` again is safe.
After the first admin login, remove `ADMIN_PASSWORD` from the
environment and change the password — it is a seeding bootstrap
secret, not a standing credential.

Before migrating a database that already contains user accounts,
check for case-duplicate emails (`Ada@x.com` vs `ada@x.com`): login
and registration treat email case-insensitively, and the
case-insensitive unique index migration will fail until duplicates
are merged by hand. Pre-check query and the full warning are in
DEPLOYMENT.md §8.

### Frontend Setup

```bash
cd frontend
npm ci
# Create frontend/.env.local with NEXT_PUBLIC_API_URL, NEXT_PUBLIC_APP_URL,
# API_BASE_URL, API_URL and NEXT_PUBLIC_SCHOOL_NAME (see
# frontend/.env.example for the full list and build-time vs runtime
# notes).
npm run dev
```

### Environment Variables

Backend (`backend/.env`, template `backend/.env.example`): `APP_*`,
`DB_*`, `FRONTEND_URL` (used for verification/reset links in emails),
`ADMIN_EMAIL` / `ADMIN_PASSWORD` (optional first super-admin, seeding
only — remove `ADMIN_PASSWORD` from the environment after first
login), `MAIL_*` (verification and password-reset mail — required for
auth flows), `TRUSTED_PROXIES` (must be set explicitly in production:
the exact proxy IP/CIDR, or `*` only where the backend is reachable
solely through the platform edge proxy — unset means deny-all, which
breaks client-IP rate limiting and https detection behind a proxy),
and Paystack/Flutterwave keys including webhook secrets. A queue
worker and exactly one scheduler must run alongside the API in every
environment: mail is queued, and pruning/maintenance tasks are
scheduled (DEPLOYMENT.md §1).

Frontend (template: root `.env.example`): `NEXT_PUBLIC_API_URL`
(default `http://localhost:8000/api/v1`), `NEXT_PUBLIC_APP_URL`
(canonical site URL for SEO/sitemap/robots), `API_BASE_URL`
(server-side rewrite target, build-time), `API_URL` (server-side SSR
fetch base, runtime), `NEXT_PUBLIC_SCHOOL_NAME` (build + runtime).

### Tests

```bash
cd backend && php artisan test        # PHPUnit, in-memory SQLite
cd frontend && npm run type-check && npm run lint && npm run build
```

CI (`.github/workflows/ci.yml`) runs backend tests (full suite on
SQLite, money/auth suites on PostgreSQL 16, Redis service, blocking
`composer audit`) plus `migrate:fresh --seed` (twice) on PostgreSQL,
frontend install/`npm audit --audit-level=high`/type-check/lint/build,
Playwright Chromium, and Docker image builds + compose validation.
The workflow file still needs a one-time commit through the GitHub UI
(the agent's GitHub App cannot push workflow files).

## Phase status

Built in 19 planned phases. Honest status:

1. Analyze Existing Project — done
2. Create Architecture — done
3. Create Design System — done
4. Build Public Website — done (settings-driven brand, real
   news/events/gallery/fees/tour, honest empty states, admin-managed
   testimonials, WhatsApp CTA + contact map from settings, gallery
   video via allowlisted YouTube/Vimeo embeds, School/WebSite/FAQ
   JSON-LD from settings)
5. Test Public Website — Playwright specs portable; browser suite needs a
   machine where Chromium downloads
6. Build Authentication — done (register, email verification, login,
   password reset, role guards, role-based login redirects)
7. Build Admissions — done (apply/track/tour, application fee via the
   payments engine, exam/interview scheduling, admission letter,
   enrollment conversion, applicant messaging, search/filter/CSV
   export, admin review, private documents)
8. Test Admissions — backend feature tests
9. Build Parent Portal — done (children, attendance, results, fees,
   payments, refunds, receipts, documents, messages, timetable)
10. Test Parent Portal — backend feature tests incl. IDOR checks
11. Build Admin Portal — done (people, classes, attendance, results,
    announcements, messages, content, fees, payments, refunds, audit)
12. Test Admin Portal — backend feature tests incl. RBAC checks
13. Integrate Payments — done, incl. refunds; sandbox run still required
14. Test Payment Flows — faked-gateway feature tests; sandbox pending
15. Security Audit — foundation + money-path items done locally; residuals in FINAL_IMPLEMENTATION_REPORT.md §8
16. Performance Audit — local measurements only (bundle/API, FINAL_IMPLEMENTATION_REPORT.md §6); no Lighthouse/production data
17. Accessibility Audit — static checks + computed contrast (§7, WhatsApp 7.67:1); no browser/screen-reader run
18. End-to-End Testing — Playwright 12-journey specs written (166 listed, mocked API); browser run pending Chromium
19. Production Readiness — deploy config + runbook done; first real
    deployment and smoke test pending

Teacher portal (own classes, attendance, unpublished results entry,
timetable, announcements) is also built. Notifications are built:
per-category (payments/admissions/announcements/messages) email +
in-app preferences, deduped delivery for payment receipts, admissions
status changes, announcement publishing and new messages, with a
bell/list UI in the parent and admin portals. Remaining: sandbox gateway
verification, real school content/photos, legal sign-off on
privacy/terms templates, first deployment.

## Documentation

- [Architecture](ARCHITECTURE.md) — phase-2 design; see the status note at
  the top for what has changed since
- [Deployment runbook](DEPLOYMENT.md)
- [Project Analysis](PROJECT_ANALYSIS.md)
