# Enterprise RBAC

Implemented role-based access control for RR Travels CRM.

## Roles

- Super Admin
- Admin
- Manager
- Agent
- Finance
- Visa Officer

## Permission Summary

| Role | Access |
| --- | --- |
| Super Admin | Full system access, can manage every module and Super Admin users |
| Admin | Full system access except Super Admin protection rules |
| Manager | Operational management access without delete-heavy admin actions |
| Agent | Leads, customers, bookings, tasks, quotes, visa read access, WhatsApp operations |
| Finance | Customers, bookings, payments, commissions, invoices, reports, notifications |
| Visa Officer | Customers, visa cases, customer timeline, tasks, document vault |

## Implementation

- Central matrix: `App\Services\RbacService`
- Route protection still uses `role:` middleware, with Super Admin automatically allowed.
- CRM resource create/read/update/delete uses the central matrix.
- Team role form supports all enterprise roles.
- Team screen includes a permission matrix table.
- Global Search filters results by role permissions.
- Notification visibility respects role targeting.

## Migration

Migration promotes the first existing Admin to Super Admin if no Super Admin exists, preventing master access lockout.
