# RR Travels CRM Architecture Audit

Date: 2026-06-06
Scope: Laravel backend, React frontend, database migrations, realtime Socket.IO service, prepared WhatsApp layer.

## Architecture Snapshot

- Laravel serves the CRM shell from `routes/web.php` and exposes session-authenticated JSON endpoints under `/api`.
- React is currently concentrated in `resources/js/app.jsx`; it contains routing, data access, forms, dashboards, local-file fallback mode, and most UI components.
- Generic CRM resources are routed through `App\Http\Controllers\CrmController`, which maps resource keys to database tables.
- Operations modules include team roles, timeline, audit logs, notifications, WhatsApp conversations/messages, document vault, commissions, lead pipeline, airline quotes, visa cases, and flight search.
- Realtime infrastructure is prepared through `realtime-server/server.js`, Socket.IO client code, and the Supervisor-managed `travel-crm-socket` process.

## Stabilization Fixes Applied

- Disabled persistent remember-login in `AuthController`; logout is now less likely to rehydrate a user session after browser refresh.
- Removed hardcoded frontend demo passwords from `resources/js/app.jsx`.
- Added optional WhatsApp webhook signature verification using `WHATSAPP_APP_SECRET`.
- Added WhatsApp/OpenAI/Socket.IO placeholders to `.env.example` so production secrets are explicit.
- Limited generic CRM list responses to 500 latest rows to avoid unbounded table downloads.
- Optimized phone-based WhatsApp customer matching by narrowing database candidates before PHP comparison.
- Added database indexes for leads, customers, bookings, payments, WhatsApp conversations, and WhatsApp messages.
- Added a testing app key and prevented the root page from invoking Vite during tests.

## Duplicate / Overlapping Code

- `resources/js/app.jsx` has overlapping generic table/form patterns: `ResourceView`, `ApiResourceView`, `ReadOnlyApiTable`, and `DataTable` cover similar display workflows.
- Frontend resource schemas, seed data, API client behavior, auth state, and module screens are all in one large file. This works, but makes future bugs harder to isolate.
- Several modules repeat form state, table rendering, loading state, and empty-state patterns that should later be extracted into shared components.

## Dead Code / Legacy Surface

- `WEB-CRM.html` and Windows batch launchers are legacy local/offline helpers. Keep only if you still want a no-server local demo mode.
- `resources/views/welcome.blade.php` is unused by the current CRM route.
- `routes/api.php` is not the main API surface; current routes live in `routes/web.php` because the CRM uses session auth.
- `WhatsappCloudApi::sendText()` is intentionally prepared-only and does not send production WhatsApp messages yet.
- Frontend `file://` localStorage mode remains in the live app bundle but is only useful for standalone local HTML fallback.

## N+1 / Query Hotspots

- `TimelineController::journey()` builds customer history through several separate lookups and loops messages per conversation. It is acceptable for small data, but should later move to paginated joined or pre-aggregated queries.
- `TeamPerformanceController::index()` loops through agents and computes leads, bookings, revenue, and response time per agent. This can become slow when team size and chat history grow.
- `CrmController::overview()` loads bookings and payments into memory for some calculations. This should eventually become aggregate SQL queries.
- React `loadAllResources()` can download every resource for reports/backup; this should be paginated or converted to a queued export when data grows.

## Security Risks

- Customer Document Vault stores files on the public disk and returns public URLs. Before uploading passports/CNIC/visa documents at scale, move these to private storage with signed download routes.
- Webhook signature verification is now available, but it only becomes strict when `WHATSAPP_APP_SECRET` is set in production.
- Auth/register endpoints should receive rate limiting before public marketing traffic increases.
- Generic CRUD endpoints depend on server-side resource allowlists, which is good, but table-specific authorization and validation should be split into dedicated services as the system grows.
- Audit logs may store full request payloads from webhooks. Review payload retention before connecting live WhatsApp traffic.

## Performance Recommendations

- Split the React app into module files: dashboard, leads, customers, inbox, timeline, documents, admin, and shared UI.
- Replace broad generic table reads with pagination, filters, and server-side search.
- Add queued jobs for expensive exports, AI summaries, and future WhatsApp message processing.
- Add database indexes as part of every new high-volume module.
- Keep Socket.IO behind Supervisor and monitor logs after each deploy.

## Enterprise Foundation Roadmap

1. Extract shared React components and API helpers from `app.jsx`.
2. Move generic CRM table behavior into typed services or dedicated controllers for important modules.
3. Make document storage private and permission-checked.
4. Add rate limiting for login, signup, and webhooks.
5. Add pagination/search to CRM resource endpoints.
6. Pre-aggregate team performance and customer timeline data.
7. Add automated regression tests for auth, CRM CRUD, timeline, documents, and WhatsApp webhook ingestion.

## Verification

- PHP syntax checks passed for changed controllers, service, route, and migration.
- Frontend production build passed with Vite.
- PHPUnit passed with 2 tests and 2 assertions.
