# RR Travels CRM Activity Feed

Date: 2026-06-06

## Implemented

- Added company-wide Activity Feed endpoint: `/api/activity-feed`.
- Added CRM sidebar module: `Activity Feed`.
- Feed is built from audit logs, so it avoids duplicate storage.
- Events are converted into readable business sentences.
- Feed refreshes when live notifications arrive.

## Supported Examples

- Agent created lead.
- Lead assigned to agent.
- Quote sent.
- Booking created.
- Manager approved booking when status changes to `Confirmed`, `Ticketed`, or `Completed`.
- Visa status changed.
- Payment received.
- Airline quote sent.

## Access Rules

- Admin and Manager can see full company-wide feed.
- Agent can see operational feed, with sensitive payment/security/team activity filtered out.

## UI

- Filter tabs: all, lead, quote, booking, visa, payment, system.
- Timeline-style cards with actor, module, event, and timestamp.
