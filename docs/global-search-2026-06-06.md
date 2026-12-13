# Global Search Engine

Implemented a central CRM search module for quick lookup across the main RR Travels operational records.

## Scope

- Leads
- Customers
- Bookings
- Payments
- Airline quotes
- Visa cases

## Access

- Admin: full search including payments
- Manager: full search including payments
- Agent: operational search without payment results

## Backend

- Endpoint: `GET /api/search?q=term`
- Controller: `App\Http\Controllers\GlobalSearchController`
- Minimum query length: 2 characters
- Each result includes module, title, subtitle, metadata, and updated timestamp.

## Frontend

- Added a `Global Search` sidebar module.
- Search is debounced to keep typing responsive.
- Results are grouped by module.
- Clicking a result opens the relevant CRM module.

## Deployment Notes

No database migration is required for this feature. Deploy with the standard pull, build, and cache clear workflow.
