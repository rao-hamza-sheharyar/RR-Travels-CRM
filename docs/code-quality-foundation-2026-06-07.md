# Code Quality Foundation

## Objective

Stabilize the RR Travels CRM codebase before adding larger enterprise modules.

## Implemented Now

- Added ESLint configuration for React code.
- Added `npm run lint`.
- Added `npm run typecheck`.
- Added `jsconfig.json` for editor/type-check awareness.
- Added PHP quality scripts:
  - `composer lint`
  - `composer format`
  - `composer quality`
- Confirmed no `console.log` calls are present in app resources.
- Added repository layer:
  - `App\Repositories\CrmRepository`
- Added service layer:
  - `App\Services\CrmOverviewService`
- Refactored `CrmController` to use the new repository/service layer for overview, listing, create, update, and delete flows.

## Standard Folder Direction

### Backend

- `app/Http/Controllers`: HTTP-only request/response orchestration
- `app/Services`: business logic and workflow orchestration
- `app/Repositories`: database read/write abstraction
- `app/Models`: Eloquent models only
- `app/Http/Middleware`: request access/security checks

### Frontend

- Current app is still mostly centralized in `resources/js/app.jsx`.
- Next refactor should split it into:
  - `resources/js/components`
  - `resources/js/pages`
  - `resources/js/services`
  - `resources/js/hooks`
  - `resources/js/config`

## API Impact

No public API endpoints were changed in this quality pass.

Existing API behavior stays the same:

- `GET /api/crm/overview`
- `GET /api/crm/{resource}`
- `POST /api/crm/{resource}`
- `PATCH /api/crm/{resource}/{id}`
- `DELETE /api/crm/{resource}/{id}`

Internally these now use `CrmRepository` and `CrmOverviewService`.

## Database Changes

No database migration is required for this quality pass.

Future database quality improvements:

- Add query log sampling table if slow query monitoring is needed.
- Add module-level audit metadata if compliance reporting grows.
- Add repository-backed models gradually for high-volume tables.

## React Pages

No new page was required for this pass.

Future React page refactor order:

1. Move dashboard into `pages/DashboardPage.jsx`.
2. Move CRM table/editor into `components/DataTable.jsx` and `components/ResourceEditor.jsx`.
3. Move File Vault into `pages/FileVaultPage.jsx`.
4. Move Team Inbox into `pages/TeamInboxPage.jsx`.
5. Move API helpers into `services/apiClient.js`.

## QA Test Cases

### Backend

1. CRM overview returns the same stats after service-layer refactor.
2. Lead create still writes audit log and returns created record.
3. Customer update still applies normalized payload and returns updated record.
4. Delete still removes record and writes audit log.
5. RBAC rules still block unauthorized create/update/delete.
6. Repository `list` orders records by `updated_at desc`.

### Frontend

1. `npm run build` succeeds.
2. `npm run lint` returns no console logs or hook violations.
3. `npm run typecheck` completes without JS project errors.
4. CRM sidebar still renders allowed modules for each role.
5. Dashboard stats load after login.
6. Create/edit/delete workflow still works for core CRM resources.

### Deployment

1. `composer install --no-dev --optimize-autoloader` succeeds.
2. `npm install` installs new ESLint/type tooling.
3. `npm run build` succeeds on VPS.
4. `php artisan optimize:clear` completes.
5. Existing live CRM login and dashboard continue working.

## Next Implementation Phase

The next pass should extract React modules from `app.jsx` into separate page/component files. That is a larger UI refactor and should be done in small commits, one page at a time, to avoid breaking the live CRM.
