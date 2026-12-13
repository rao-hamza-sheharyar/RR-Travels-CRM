# RR Travels CRM Notification Engine

Date: 2026-06-06

## Implemented

- Added central `NotificationEngine` service.
- Added event-aware notification fields:
  - `event_key`
  - `email_to`
  - `email_sent_at`
  - `email_error`
- Notifications are stored in `realtime_notifications`.
- Notifications are broadcast through Socket.IO for live in-app updates.
- Email notifications are sent through Laravel Mail.
- If email fails, the CRM request still succeeds and the error is saved on the notification row.

## Supported Events

- `lead_assigned`
- `quote_sent`
- `payment_received`
- `visa_updated`
- `booking_created`

## Event Triggers

- Lead assigned: when a lead owner is set or changed.
- Quote sent: when a lead moves into a quote stage, or an airline quote is created.
- Payment received: when a payment status becomes `Paid`.
- Visa updated: when a visa case is updated.
- Booking created: when a booking is created.

## Delivery Channels

- In-app notification center.
- Socket.IO realtime popup/feed.
- Email via `MAIL_*` settings.

## Email Notes

- Current default mailer can be `log`, which records emails in Laravel logs.
- Production SMTP can be enabled by setting:
  - `MAIL_MAILER=smtp`
  - `MAIL_HOST`
  - `MAIL_PORT`
  - `MAIL_USERNAME`
  - `MAIL_PASSWORD`
  - `MAIL_FROM_ADDRESS`
  - `MAIL_FROM_NAME`
