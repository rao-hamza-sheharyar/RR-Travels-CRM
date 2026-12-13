# RR Travels CRM Database Optimization

Date: 2026-06-06

## Changes Implemented

- Added normalized relationship columns for high-value CRM tables:
  - `bookings.customer_id`
  - `bookings.package_id`
  - `payments.customer_id`
  - `payments.booking_id`
  - `payments.agent_id`
  - `crm_tasks.customer_id`
  - `crm_tasks.lead_id`
  - `crm_tasks.assignee_id`
  - `visa_cases.customer_id`
  - `commissions.user_id`
  - `commissions.booking_id`
- Added foreign key rules:
  - Customer documents, tasks, and visa cases cascade when their customer/lead is deleted.
  - Financial and audit-style records keep history by setting deleted references to `null`.
  - WhatsApp messages and summaries already cascade from conversations.
- Added missing payment detail columns used by invoice workflows, guarded with `Schema::hasColumn` so existing VPS columns are not duplicated.
- Backfilled relationship IDs from existing names, booking numbers, package titles, and agent names.
- Added lookup indexes for tasks, airline quotes, visa cases, commissions, documents, timeline events, audit logs, and notifications.

## Slow Query Fixes

- Dashboard overview no longer loads all bookings and payments into memory.
- Upcoming bookings and recent payments are now limited and ordered directly in SQL.
- Customer timeline loads WhatsApp messages for all matching conversations in one query instead of one query per conversation.
- Team response-time calculation now loads all messages for an agent's conversations in one grouped query instead of one query per conversation.
- New writes now auto-fill normalized IDs when users enter customer names, booking numbers, package titles, and agent names.

## Remaining Normalization Work

- The UI still displays friendly names such as `customer_name`, `agent_name`, and `booking_no`; those are kept for readability and backward compatibility.
- A future refactor can move forms to ID-based dropdowns while still showing names.
- Customer matching by phone still uses suffix matching for imported/manual data; a future `normalized_phone` column would make this faster and cleaner.
