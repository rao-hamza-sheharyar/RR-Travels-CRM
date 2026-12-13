# RR Travels CRM Error Monitoring

Date: 2026-06-06

## Implemented

- Added centralized `crm_error_logs` table.
- Backend Laravel exceptions are automatically recorded through the global exception reporter.
- Frontend browser errors and unhandled promise errors are posted to `/api/error-logs/client`.
- Admin-only Error Dashboard added to the CRM sidebar.
- Admin can inspect:
  - Error message
  - User ID
  - Route
  - URL
  - Browser
  - Exception class
  - Stack trace
  - Timestamp
  - Resolved status
- Admin can mark errors as resolved.

## Stored Fields

- `message`
- `user_id`
- `source`: backend or frontend
- `route`
- `url`
- `browser`
- `stack_trace`
- `status_code`
- `ip_address`
- `created_at`
- `resolved_at`

## Notes

- Error capture is intentionally database-backed so it works on the current VPS without a paid monitoring service.
- Stack traces are truncated before storage to avoid oversized rows.
- The frontend reporter deduplicates repeated browser errors for 15 seconds.
- Future upgrade: send critical errors to email/Slack and add daily error summary.
