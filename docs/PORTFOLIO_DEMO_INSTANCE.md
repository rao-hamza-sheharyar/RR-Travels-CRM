# RR Travels CRM Portfolio Demo Instance

This runbook creates a separate portfolio/staging CRM at:

`https://demo.crmrrtravels.co.uk`

Do not enable `PORTFOLIO_DEMO_MODE=true` on the live CRM at `https://crmrrtravels.co.uk`.

## Live vs Demo

| Instance | Domain | Database | Demo Mode | Data |
| --- | --- | --- | --- | --- |
| Live CRM | `crmrrtravels.co.uk` | live production DB | `PORTFOLIO_DEMO_MODE=false` | real RR Travels business data |
| Portfolio Demo | `demo.crmrrtravels.co.uk` | separate demo DB | `PORTFOLIO_DEMO_MODE=true` | fake/sanitized demo data only |

## Safety Rules

- Never copy the production database into the demo instance unless it is fully sanitized first.
- Prefer a fresh empty demo database seeded with `php artisan portfolio:seed-demo-instance`.
- Never put Stripe live secret keys in the demo `.env`.
- Use `MAIL_MAILER=log`.
- Keep WhatsApp sending disabled or unconfigured.
- Keep Google/Meta sheet sync disabled or pointed only to fake demo sheets.
- Use only demo users and fake customers.
- The public `/case-study` page is safe and must not include real customer screenshots or private details.

## Demo Users

The seed command creates:

| Role | Email | Password |
| --- | --- | --- |
| Demo Super Admin | `demo.superadmin@rrtravels.demo` | `DemoCRM@2026!` |
| Demo Agent | `demo.agent@rrtravels.demo` | `DemoCRM@2026!` |
| Demo Finance | `demo.finance@rrtravels.demo` | `DemoCRM@2026!` |

## Server Setup

```bash
cd /var/www
git clone https://github.com/tradershozi08-lang/travel-crm.git travel-crm-demo
cd /var/www/travel-crm-demo
git checkout demo-bug-fixes
cp .env.portfolio-demo.example .env
php artisan key:generate
```

Create a separate MySQL database and user:

```sql
CREATE DATABASE travel_crm_demo CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE USER 'travel_crm_demo'@'localhost' IDENTIFIED BY 'CHANGE_ME_DEMO_DB_PASSWORD';
GRANT ALL PRIVILEGES ON travel_crm_demo.* TO 'travel_crm_demo'@'localhost';
FLUSH PRIVILEGES;
```

Install dependencies and build assets:

```bash
composer install --no-dev --optimize-autoloader
npm install
npm run build
php artisan migrate --force
php artisan portfolio:seed-demo-instance
php artisan config:clear
php artisan cache:clear
php artisan route:clear
php artisan view:clear
```

## Nginx Vhost Example

```nginx
server {
    listen 80;
    server_name demo.crmrrtravels.co.uk;
    root /var/www/travel-crm-demo/public;

    index index.php index.html;

    add_header X-Robots-Tag "noindex, nofollow" always;

    location / {
        try_files $uri $uri/ /index.php?$query_string;
    }

    location ~ \.php$ {
        include snippets/fastcgi-php.conf;
        fastcgi_pass unix:/run/php/php8.3-fpm.sock;
    }

    location ~ /\.ht {
        deny all;
    }
}
```

Enable HTTPS:

```bash
certbot --nginx -d demo.crmrrtravels.co.uk
```

## Demo Content Included

The seed command creates fake:

- Super Admin, Agent, and Finance users
- Meta Ads lead
- Customer
- WhatsApp conversation and messages
- Booking
- Passenger
- Payment/invoice style record
- Stripe payment link request with test-looking IDs
- E-Sign record

All names, emails, phones, messages, payments, and booking references are synthetic.

## Case Study Page

Open:

`https://demo.crmrrtravels.co.uk/case-study`

The page explains:

- Agent Panel
- Super Admin Panel
- Finance Panel
- WhatsApp CRM
- Google Sheet/Meta lead sync
- Booking management
- Payment link workflow
- E-Sign
- Invoices and receipts
- Dashboard reports
- Role based access
- Audit/security controls

## Demo Mode Badge

When `PORTFOLIO_DEMO_MODE=true`, the CRM top bar shows:

`Portfolio Demo Mode`

API JSON responses are masked by `MaskPortfolioDemoData` so private fields are replaced with safe demo values.

## Validation Checklist

Run after deployment:

```bash
php artisan migrate --force
php artisan portfolio:seed-demo-instance
npm run build
```

Then verify:

- `https://crmrrtravels.co.uk` still has `PORTFOLIO_DEMO_MODE=false`.
- `https://demo.crmrrtravels.co.uk` has `PORTFOLIO_DEMO_MODE=true`.
- Demo login works for Super Admin, Agent, and Finance.
- Demo CRM shows fake leads/bookings/invoices/payment links/e-sign/WhatsApp.
- No real customer names, emails, phones, WhatsApp messages, card details, payment details, or private booking details appear.
- Stripe, WhatsApp sending, email sending, and Google Sheet sync are disabled or test-only.
- `/case-study` is public and portfolio-safe.
