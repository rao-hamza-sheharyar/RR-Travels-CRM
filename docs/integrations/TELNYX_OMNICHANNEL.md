# Telnyx Omnichannel Integration

## Purpose

Telnyx is the provider for new RR Travels CRM programmable voice traffic and, after separate approval, WhatsApp traffic. Historical Twilio, Meta and 360dialog communication rows remain read-only in the CRM for audit continuity; the cutover does not delete customer messages, calls, leads, bookings or timeline records.

The allocated UK local number is:

```text
+44 20 4620 6160
```

This is a GB local/geographic number. It is not SMS-capable. Keep SMS disabled for this number. Voice must not be enabled until the regulatory status is cleared and the number is assigned to a Telnyx Voice API Application or SIP Connection.

WhatsApp is a separate onboarding flow. Do not assume the local number is WhatsApp-ready merely because it supports voice. Telnyx must confirm that the number can be assigned to the required Messaging Profile and the Meta/Telnyx WhatsApp sender must be verified before CRM WhatsApp sending is enabled.

## Security model

- API keys, webhook public keys and recording encryption keys are stored only in the production `.env` file.
- Keys must never be committed to GitHub, pasted into support tickets or exposed to browser JavaScript.
- Webhooks use Telnyx Ed25519 signature verification with timestamp replay protection.
- Webhook event IDs are unique and idempotent.
- Raw provider events are retained in `telnyx_webhook_events` for diagnostics and audit.
- Recording audio is downloaded by the queue worker into private CRM storage and encrypted using libsodium secretstream XChaCha20-Poly1305.
- Decrypted recordings are streamed only through authenticated role-restricted endpoints with access logging and no-store response headers.
- Staff acknowledgement, caller notice, opt-out, retention, deletion and legal-hold actions are audited.
- Legacy Twilio and 360dialog webhook CSRF exemptions are removed.
- Existing provider history is preserved but is not used for new outbound traffic.

## Required production environment

Copy the values from `.env.telnyx.example` into the server `.env` and fill them directly on the VPS:

```dotenv
TELNYX_ENABLED=false
TELNYX_API_KEY=
TELNYX_PUBLIC_KEY=
TELNYX_PHONE_NUMBER=+442046206160
TELNYX_MESSAGING_PROFILE_ID=
TELNYX_VOICE_CONNECTION_ID=
TELNYX_SMS_ENABLED=false
TELNYX_WHATSAPP_ENABLED=false
TELNYX_VOICE_ENABLED=false
TELNYX_REQUEST_TIMEOUT=10
TELNYX_WEBHOOK_TOLERANCE_SECONDS=300
TELNYX_MESSAGING_WEBHOOK_URL=https://crmrrtravels.co.uk/webhooks/telnyx/messaging
TELNYX_VOICE_WEBHOOK_URL=https://crmrrtravels.co.uk/webhooks/telnyx/voice
TELNYX_VOICE_FAILOVER_WEBHOOK_URL=

TELNYX_CALL_RECORDING_ENABLED=false
TELNYX_RECORDING_WEBHOOK_URL=https://crmrrtravels.co.uk/webhooks/telnyx/recordings
TELNYX_RECORDING_CUSTOMER_NOTICE_ENABLED=true
TELNYX_RECORDING_NOTICE_VERSION=2026-07-22-v1
TELNYX_RECORDING_NOTICE_TEXT="This call may be recorded by R R Travels Limited for booking accuracy, customer service quality, staff training and dispute handling. To continue without recording, press 9 now. Otherwise, please remain on the line."
TELNYX_RECORDING_OPT_OUT_DIGIT=9
TELNYX_RECORDING_NOTICE_VOICE=female
TELNYX_RECORDING_NOTICE_LANGUAGE=en-GB
TELNYX_RECORDING_NOTICE_TIMEOUT_MILLIS=5000
TELNYX_RECORDING_FORMAT=mp3
TELNYX_RECORDING_CHANNELS=dual
TELNYX_RECORDING_TRACK=both
TELNYX_RECORDING_PLAY_BEEP=true
TELNYX_RECORDING_MAX_LENGTH_SECONDS=14400
TELNYX_RECORDING_RETENTION_DAYS=90
TELNYX_RECORDING_STORAGE_DISK=local
TELNYX_RECORDING_ENCRYPTION_KEY=
TELNYX_DELETE_PROVIDER_RECORDING_AFTER_DOWNLOAD=false

TWILIO_OMNICHANNEL_ENABLED=false
WHATSAPP_PROVIDER=telnyx
WHATSAPP_SEND_ENABLED=false
```

Keep all Telnyx channel and recording flags false until the matching Telnyx portal setup, controlled tests and privacy review are complete.

Generate the recording encryption key directly on the VPS. Do not paste the generated value into chat or GitHub:

```bash
php -r 'echo "base64:".base64_encode(random_bytes(32)).PHP_EOL;'
```

Store the output as `TELNYX_RECORDING_ENCRYPTION_KEY` and keep an encrypted operational backup. Losing this key makes stored recordings undecryptable.

## Telnyx Portal setup

### API credentials

1. Create a restricted production API key.
2. Copy the Telnyx webhook public key.
3. Store both values directly in the production `.env`.
4. Rotate any key that has been exposed outside the server.

### SMS

The allocated number `+442046206160` is a GB local/geographic number and does not support SMS. Keep:

```dotenv
TELNYX_SMS_ENABLED=false
```

If RR Travels needs two-way SMS, purchase a separate SMS-capable GB mobile number and assign that number to a Messaging Profile. Do not attach SMS assumptions to the local London number.

### Voice and number attachment

The CRM provides webhook endpoints; the number itself is attached inside the Telnyx Portal or Telnyx API by assigning it to a Voice API Application or SIP Connection.

1. Clear the Telnyx regulatory status for the number.
2. Create a Voice API Application or SIP Connection.
3. Attach an Outbound Voice Profile where required.
4. Set webhook API version 2.
5. Set the Voice API Application primary webhook URL to:

```text
https://crmrrtravels.co.uk/webhooks/telnyx/voice
```

6. The recording event endpoint is:

```text
https://crmrrtravels.co.uk/webhooks/telnyx/recordings
```

The primary voice endpoint already accepts recording events. Use the recording endpoint only when the Telnyx configuration offers a separate event-specific webhook destination.

7. Assign the number to the Voice API Application and copy its application/connection ID to `TELNYX_VOICE_CONNECTION_ID`.
8. Configure the agent audio destination separately through Telnyx SIP, WebRTC or an approved agent phone bridge. The CRM API can create and track call legs, but a talk path requires an agent endpoint and Call Control flow.
9. Only after controlled inbound and outbound call tests succeed, set `TELNYX_VOICE_ENABLED=true`.

### Privacy-controlled call recording

The CRM recording page is:

```text
https://crmrrtravels.co.uk/call-recordings
```

The recording flow is designed for CRM-initiated calls:

1. An authorised staff member starts a recorded call from the recording page and must acknowledge the staff recording policy.
2. When the customer answers, the CRM asks Telnyx to play the configured notice.
3. The customer can press the configured opt-out digit to continue without recording.
4. If the customer does not opt out, the CRM starts dual-channel recording and records the notice version and audit trail.
5. When Telnyx sends `call.recording.saved`, the queue worker retrieves the recording, validates the download host and size, hashes it and stores an encrypted private copy.
6. Access and downloads are logged. Agents can access only recordings linked to their own calls; managers and administrators have broader operational access.
7. Administrators can apply legal holds and securely delete local and provider copies.
8. A daily scheduled task purges expired recordings that are not under legal hold.

Do not enable recording merely because the code is deployed. Before setting `TELNYX_CALL_RECORDING_ENABLED=true`:

- Confirm the Voice Application and agent audio path work.
- Confirm the customer notice plays before recording starts.
- Confirm pressing the opt-out digit prevents recording.
- Confirm signed `call.recording.saved` events arrive.
- Confirm the Supervisor queue worker downloads and encrypts the file.
- Confirm the Scheduler is running every minute so retention policies execute.
- Review the notice text, lawful basis, retention period, staff policy and privacy policy with the person responsible for UK data protection compliance.

### WhatsApp

1. Confirm with Telnyx that the selected local number is eligible for the required Messaging Profile and WhatsApp Embedded Signup.
2. Complete Telnyx WhatsApp Embedded Signup.
3. Connect the approved Meta Business Account and WABA.
4. Verify the number, using voice-call verification where appropriate for a landline/local number.
5. Configure approved templates for conversations outside the 24-hour customer service window.
6. Use the messaging webhook URL:

```text
https://crmrrtravels.co.uk/webhooks/telnyx/messaging
```

7. Set `TELNYX_WHATSAPP_ENABLED=true` and `WHATSAPP_SEND_ENABLED=true` only after the sender status is approved.

## CRM endpoints

```text
POST /webhooks/telnyx/messaging
POST /webhooks/telnyx/voice
POST /webhooks/telnyx/recordings
GET  /api/telnyx/status
GET  /api/telnyx/setup
GET  /api/whatsapp/status
POST /api/whatsapp/conversations/{id}/messages
POST /api/leads/{lead}/send-whatsapp
POST /api/leads/{lead}/call
POST /api/leads/{lead}/recorded-call
GET  /api/call-recordings
GET  /api/call-recordings/{id}/download
POST /api/call-recordings/{id}/stop
PATCH /api/call-recordings/{id}/legal-hold
DELETE /api/call-recordings/{id}
GET  /call-recordings
```

The existing lead and WhatsApp UI endpoints remain stable, while the provider implementation is Telnyx. The Lead Workspace provider notice is derived from Telnyx configuration and must never display Twilio as the active provider.

## Deployment

```bash
cd /var/www/travel-crm
git pull --ff-only origin fix/p0-security-integrations
php artisan migrate --force
php artisan optimize:clear
php artisan queue:restart
```

No frontend build is required for this backend provider and recording deployment.

Verify:

```bash
php artisan route:list | grep -E 'telnyx|call-recordings|api/whatsapp/status'
php artisan migrate:status | grep -E 'telnyx_webhook|call_recording'
php artisan schedule:list | grep telnyx
php -m | grep -i sodium
supervisorctl status
```

The VPS must also run Laravel Scheduler every minute, commonly through cron:

```cron
* * * * * cd /var/www/travel-crm && /usr/bin/php artisan schedule:run >> /dev/null 2>&1
```

Check existing cron/systemd configuration before adding a duplicate scheduler entry.

## Activation sequence

1. Deploy code with all Telnyx and recording flags false.
2. Run migrations and keep the Supervisor queue worker running.
3. Confirm Laravel Scheduler is running.
4. Clear the number regulatory status.
5. Configure API key, webhook public key and recording encryption key.
6. Create and assign the Voice API Application or SIP Connection.
7. Test signed voice webhooks and the agent talk path.
8. Enable voice only.
9. Review the recording privacy process and run a controlled notice/opt-out/encrypted-storage test.
10. Enable call recording only after that test passes.
11. Keep SMS disabled for the GB local number.
12. Complete WhatsApp onboarding separately and enable it only after approval.
13. Monitor `telnyx_webhook_events`, `telnyx_call_recordings`, `telnyx_call_recording_audits`, queue failures and CRM error logs.

## Rollback

Set:

```dotenv
TELNYX_CALL_RECORDING_ENABLED=false
TELNYX_ENABLED=false
TELNYX_SMS_ENABLED=false
TELNYX_WHATSAPP_ENABLED=false
TELNYX_VOICE_ENABLED=false
```

Then run:

```bash
php artisan optimize:clear
php artisan queue:restart
```

Disabling recording prevents new recording commands. It does not automatically delete existing recordings or audit records. Use the retention and secure deletion controls instead. Do not delete the Telnyx event ledger or historical communication records during rollback.
