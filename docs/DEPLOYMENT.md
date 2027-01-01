# Deployment & Environment Guide

Operational configuration for local development, Render production hosting, Vercel SPA proxying, and third-party services (Brevo, Paystack, Termii SMS).

---

## 1. Environment Variables

### Core App & URLs
```env
APP_NAME=Kafinta
APP_ENV=production
APP_KEY=base64:...
APP_DEBUG=false
APP_URL=https://your-api.onrender.com
FRONTEND_URL=https://user-frontend-qaudris-projects.vercel.app
# ADMIN_URL=https://admin.example.com
```
- `config/cors.php` derives `allowed_origins` automatically from `FRONTEND_URL`, `ADMIN_URL`, and `APP_URL` (plus `http://localhost:3000` and `http://127.0.0.1:3000` when `APP_ENV !== 'production'`).
- Override with comma-separated `CORS_ALLOWED_ORIGINS` or regex `CORS_ALLOWED_ORIGIN_PATTERNS` if preview URLs need direct cross-origin access.

### Session & Sanctum Cookies (Vercel Rewrites ↔ Render)
```env
SESSION_DRIVER=database
SESSION_LIFETIME=10080
SESSION_DOMAIN=
SESSION_SECURE_COOKIE=true
SESSION_SAME_SITE=none
QUEUE_CONNECTION=database
```
- Leave `SESSION_DOMAIN` unset/empty so cookies are host-only and accepted when Vercel (`vercel.json`) rewrites `/api/*` and `/sanctum/*` to Render.
- `config/sanctum.php` automatically adds the host/port parsed from `FRONTEND_URL` to `sanctum.stateful`.
- For plain HTTP local development (`http://localhost:8000` + `http://localhost:3000`), set `SESSION_SECURE_COOKIE=false` and `SESSION_SAME_SITE=lax` in `.env`.

### Email (Brevo HTTP API)
```env
MAIL_MAILER=brevo
BREVO_API_KEY=xkeysib-...
MAIL_FROM_ADDRESS=verified-sender@yourdomain.com
MAIL_FROM_NAME="${APP_NAME}"
```
- `MAIL_MAILER=brevo` sends via Symfony Brevo HTTP API over HTTPS (avoids SMTP port blocks on cloud hosts).
- Sender address/domain must be verified in Brevo.

### Paystack & Checkout Policy
```env
PAYSTACK_PUBLIC_KEY=pk_live_...
PAYSTACK_SECRET_KEY=sk_live_...
PAYSTACK_CURRENCY=NGN
PAYSTACK_CALLBACK_URL="${APP_URL}/api/payments/paystack/callback"
# Optional override; defaults to FRONTEND_URL:
# PAYSTACK_FRONTEND_URL=https://user-frontend-qaudris-projects.vercel.app

CHECKOUT_DEFAULT_SHIPPING_METHOD=standard
CHECKOUT_UNPAID_ORDER_EXPIRY_MINUTES=30
CHECKOUT_REFUND_WINDOW_HOURS=24
CHECKOUT_ESCROW_HOLD_HOURS=48
CHECKOUT_PLATFORM_FEE_RATE=0.10
PAYSTACK_AUTO_PAYOUTS=false
```
- Set Paystack webhook URL in the Paystack Dashboard to: `https://your-api-host/api/payments/paystack/webhook`.

### SMS OTP (`ONB-01`)
```env
# Use 'log' locally/staging (writes 6-digit OTP to storage/logs/laravel.log)
SMS_DRIVER=log
SMS_OTP_TTL_MINUTES=10
SMS_OTP_MAX_ATTEMPTS=5

# Set to 'termii' in production for Nigerian carrier DND delivery:
# SMS_DRIVER=termii
# TERMII_API_KEY=...
# TERMII_SENDER_ID=Kafinta
# TERMII_CHANNEL=dnd
```

---

## 2. Local Development Setup

```bash
cp .env.example .env
composer install
php artisan key:generate
php artisan migrate
php artisan seed:copy-images
php artisan db:seed
php artisan storage:link
```

Run app + queue worker locally:
```bash
php artisan serve
php artisan queue:work --queue=high,default --sleep=3 --tries=3 --timeout=120
```

Run automated test suite (uses SQLite `:memory:` via `phpunit.xml`):
```bash
php artisan test
```

---

## 3. Render Container Startup & Background Processes

### Deploy Script (`scripts/00-laravel-deploy.sh`)
Runs on startup before Supervisor launches services:
1. `php artisan config:cache`
2. `php artisan migrate --force`
3. `php artisan seed:copy-images`
4. `php artisan db:seed-if-empty` *(skips seeding if `categories` already has rows; run `php artisan db:seed --class=ShippingRateSeeder --force` manually once on existing DBs if `shipping_rates` is empty)*
5. `php artisan storage:link`

### Supervisor (`conf/supervisor/supervisord.conf`)
Starts three processes inside the Render web container:
- `php-fpm`
- `nginx`
- `queue-worker` (`scripts/queue-worker.sh`, processing `high,default` queues)

*(Note: Free Render web services sleep after 15 minutes of inactivity, pausing the co-located worker until the next inbound request.)*

### Required Scheduler (`app/Console/Kernel.php`)
`Kernel::schedule()` defines:
- `orders:expire-unpaid` — `everyFiveMinutes()` (cancels expired `pending` unpaid orders and restores stock)
- `payouts:release-escrow` — `everyFifteenMinutes()` (releases mature undisputed seller escrow earnings)
- `tokens:prune` — `daily()`
- `cart:clean-expired` — `daily()`

Configure a Render Cron Job (or Supervisor program) running `php artisan schedule:run` every 5 minutes so expired unpaid orders restock automatically.
