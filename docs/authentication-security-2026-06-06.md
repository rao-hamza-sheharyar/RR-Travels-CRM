# RR Travels CRM Authentication & Security Hardening

Date: 2026-06-06

## Implemented

- Added rate limiting:
  - Login: 5 attempts per minute per email/IP and 20 attempts per hour per IP.
  - Signup: 2 attempts per minute and 10 attempts per hour per IP.
  - Authenticated CRM API: 120 requests per minute per user.
  - WhatsApp webhooks: 300 requests per minute per IP.
- Added login audit trail in `login_events`:
  - Email
  - User
  - Status: success, failed, blocked
  - IP address
  - Browser/device user agent
  - Suspicious flag
  - Reason
- Added suspicious login detection:
  - Multiple failed login attempts in 30 minutes.
  - Login from new IP address.
  - Login from new browser/device.
  - Inactive user login attempt.
- Added user last-login tracking:
  - `last_login_at`
  - `last_login_ip`
  - `last_user_agent`
- Added session management:
  - Admin/Manager can view active sessions.
  - Admin can revoke another user's session.
  - Any user can revoke their own other sessions.
- Tightened financial permissions:
  - Agents no longer see commissions through the CRM resource API.
  - Admin and Manager keep operational finance access.
- Added CRM Security page:
  - Active sessions
  - Login audit trail
  - Revoke other sessions action

## Reviewed

- Auth routes are protected with `auth` / `guest` middleware.
- Role middleware is registered in `bootstrap/app.php`.
- Admin has full access.
- Manager has broad operational access but no deletes through generic CRM controller.
- Agent access remains limited to operational work modules.

## Recommended Next Controls

- Add two-factor authentication for Admin and Manager accounts.
- Add email notifications for suspicious Admin login.
- Make document vault private before storing passports/CNIC at scale.
- Add subscription/payment enforcement server-side for paid users.
