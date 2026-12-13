# WhatsApp Admin Send + Agent Monitoring

## Requirement

CRM should monitor WhatsApp Business App and Cloud API conversations for the team, but sending from CRM must be restricted to Admin users only.

## Implemented

- Agents can view WhatsApp conversations.
- Agents can view incoming/outgoing messages.
- Agents can monitor customer timeline activity.
- Agents cannot see the CRM reply box.
- Agents cannot send via direct API call.
- Admin and Super Admin can send replies from CRM.
- CRM-sent admin messages are stored with `direction = outbound_admin`.
- WhatsApp Business App mirrored outbound messages are stored with `direction = outbound_app` when Meta sends them in webhook payloads.
- Incoming customer messages are stored with `direction = inbound`.
- Message status webhooks are stored as raw webhook history even if the related message is not already in CRM.

## Permission

New permission:

- `whatsapp.send_message`

Allowed:

- Super Admin
- Admin

Blocked:

- Manager
- Agent
- Finance
- Visa Officer

View permissions:

- `whatsapp.view_conversations`
- `whatsapp.view_messages`

Agents keep monitoring access through the WhatsApp module.

## Database

Added to `whatsapp_messages`:

- `sent_by_name`
- `customer_number`
- `media_url`
- `template_name`

Added `whatsapp_webhook_events` for raw webhook history:

- message events
- mirrored app outbound events
- message status events

## Environment

CRM sending remains controlled by:

```env
WHATSAPP_SEND_ENABLED=true
```

If this is false, even Admin send will not call Meta Cloud API.
