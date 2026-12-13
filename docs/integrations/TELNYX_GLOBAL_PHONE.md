# Telnyx Global CRM Phone

This module keeps one Telnyx WebRTC connection alive for each logged-in calling agent while at least one CRM tab remains open.

## Browser behavior

- The first enabled CRM tab owns the WebRTC connection.
- Other CRM tabs use `BroadcastChannel` and the Web Locks API to control the owner tab without opening duplicate Telnyx sockets.
- Incoming calls show a global floating panel, ringtone, title alert and browser desktop notification.
- An agent can work in Dashboard, Leads, Bookings, WhatsApp or another browser tab and still receive the notification.
- The browser must remain open with at least one CRM tab. A closed browser, sleeping computer or disconnected internet connection is treated as offline after the presence TTL.
- The first browser permission grant is initiated by the **Enable calling** button. Later CRM logins reconnect automatically.

## Ring group

When `TELNYX_PARALLEL_RING_ENABLED=true`, every online and available endpoint whose CRM role is listed in `TELNYX_RING_GROUP_ROLES` rings in parallel. The first answered agent leg wins under a database row lock. Other ringing legs are cancelled and their endpoints return to available.

The default role list is `Agent`, so Super Admin and Admin users do not ring unless explicitly added.

## Assisted transfer

The connected agent selects an available target agent. The original customer-agent call remains connected while the target rings. After the target answers, the customer is re-bridged to the target and the source leg is released. If the target rejects, times out or the bridge fails, the original call remains connected and the failed attempt is recorded.

Transfer attempts are stored in `telnyx_call_transfers`; parallel agent legs are stored in `telnyx_call_ring_legs`.

## Provisioning

Provision all active users with the `Agent` role:

```bash
php artisan telnyx:provision-agent-team --roles=Agent
```

Existing active WebRTC endpoints are skipped. Use `--replace` only for controlled credential rotation.

## Safe activation order

1. Deploy code and run migrations.
2. Keep all Telnyx feature flags disabled.
3. Provision the agent team.
4. Confirm every agent can grant microphone and notification permission.
5. Enable Telnyx voice and contact-centre flags with recording still disabled.
6. Test one inbound call, first-answer-wins cancellation and one failed/successful transfer.
7. Keep call recording disabled until the parallel media path completes a separate compliance test.
