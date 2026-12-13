# RR Travels CRM QA Testing

This QA system is designed for staging first. If it must run on production, it creates and removes only records with the `QA-DEMO-` prefix.

## Setup

```bash
cd /var/www/travel-crm
composer install --no-dev --optimize-autoloader
npm install
npx playwright install --with-deps
php artisan migrate --force
```

Set Playwright environment variables:

```bash
export QA_BASE_URL="https://your-crm-domain.example"
export QA_SUPER_ADMIN_EMAIL="super-admin@example.com"
export QA_SUPER_ADMIN_PASSWORD="..."
export QA_AGENT_EMAIL="agent@example.com"
export QA_AGENT_PASSWORD="..."
export QA_FINANCE_EMAIL="finance@rrtravels.co.uk"
export QA_FINANCE_PASSWORD="..."
```

## Backend QA Commands

Seed a safe complete demo journey:

```bash
php artisan qa:seed-demo-flow
```

Validate the demo journey:

```bash
php artisan qa:run-demo-flow
```

Seed and validate in one step:

```bash
php artisan qa:run-demo-flow --seed
```

Cleanup only QA demo records:

```bash
php artisan qa:cleanup-demo-flow
```

Run CRM health diagnostics:

```bash
php artisan qa:crm-health-check
```

Expected validation output should show `PASS` for core records:

```text
[PASS] Lead created
[PASS] Lead appears in Lead Control
[PASS] Customer created/linked
[PASS] Booking created/linked
[PASS] Payment appears
[PASS] Finance pending task created
[PASS] Finance dashboard stats update
```

Optional features may show `SKIP` if a table/column is not installed.

## PHPUnit

```bash
php artisan test --filter=QaDemoFlowCommandTest
php artisan test
```

## Playwright E2E

Headless:

```bash
npm run test:e2e
```

Headed browser:

```bash
npm run test:e2e:headed
```

Open HTML report:

```bash
npm run test:e2e:report
```

Playwright stores screenshots, videos, and traces on failure.

## Recommended Staging Flow

```bash
php artisan qa:seed-demo-flow --force
php artisan qa:run-demo-flow
npm run test:e2e
php artisan qa:cleanup-demo-flow --force
```

## Safety Rules

- Demo records use the `QA-DEMO-` prefix.
- Cleanup searches for `QA-DEMO-` and linked QA child rows only.
- Do not edit the cleanup command to search generic text like `demo` or `test`.
- Take a database backup before running any QA on production.
- Prefer staging/test databases for full browser automation.
