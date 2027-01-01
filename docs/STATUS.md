# Kafinta Backend Status & Roadmap

Single source of truth tracking implemented systems, intentionally deferred items, post-MVP enhancements, and production rollout checks.

**Legend:** `✅ Done` · `⬜ Open` · `⏸️ Deferred`

---

## 1. System Implementation Status

| Area | Item | Status | Summary |
|---|---|---|---|
| **Security & Proxy** | Admin catalogue gating (`CAT-01`, `CAT-02`) | ✅ Done | Catalogue writes (`categories`, `locations`, `subcategories`, `attributes`, `attributes.values`, `/attributes/subcategory/{id}/attach`) require `auth:sanctum` + `role:admin`. |
| **Security & Proxy** | Private KYC storage (`ONB-03`, `ONB-05`) | ✅ Done | KYC files upload to private `local` disk, download only via `GET /api/sellers/{seller}/document` (owner/admin), and payloads are never logged. |
| **Security & Proxy** | Debug route gating (`A-05`) | ✅ Done | `/api/verification-tokens*`, `/api/auth/test-socialite`, and `/api/auth/test-google-config` are wrapped in `app()->environment('local')`. |
| **Security & Proxy** | Env-driven CORS & Sanctum cookies (`B-10`) | ✅ Done | `config/cors.php` derives `allowed_origins` from `CORS_ALLOWED_ORIGINS` or `FRONTEND_URL` / `ADMIN_URL` / `APP_URL`; `SESSION_DOMAIN` defaults to host-only. |
| **Auth** | Signup email validation & session (`A-06`, `A-09`) | ✅ Done | Signup validates `email` format/uniqueness and logs in with a normal session (`remember = false`, no 30-day `remember_web_*` cookie). |
| **Auth** | Unauthenticated 2FA login challenge (`A-01`) | ✅ Done | Login returns `challenge_token` when 2FA is active; `POST /api/2fa/challenge` verifies 6-digit email or recovery codes and logs in. |
| **Auth / Email** | DB-backed verification/reset & queue (`B-08`, `NOTIF-03`) | ✅ Done | `EmailService` falls back to `email_verification_tokens` / `password_reset_tokens` on cache flush; Supervisor runs `queue-worker` with Brevo HTTP API transport. |
| **Sellers** | Consolidated onboarding & category alignment (`ONB-14`) | ✅ Done | Added `POST /api/seller/onboard`, `sellers.business_category_id` FK (`categories`), `city`, `state`, `years_in_business`, and structured `errors` validation. |
| **Sellers** | SMS OTP & high-risk payout gating (`ONB-01`, `ONB-13`) | ✅ Done | `SmsOtpService` supports `log` (dev/staging) and `termii` (prod) via `POST /api/seller/send-phone-otp` & `/verify-phone`. Phone OTP is optional for onboarding but required before bank updates or payouts. |
| **Sellers** | KYC review workflow & multi-doc upload (`ONB-04`, `ONB-06`, `B-01`) | ✅ Done | Supports up to 2 ID files (`id_documents`), `GET /api/admin/kyc/pending`, `/approve`, `/reject`, and separates `is_verified` from basic onboarding. |
| **Sellers** | Paystack bank lookup, earnings & payouts (`SD-01`, `B-14`) | ✅ Done | `GET /api/seller/banks`, `POST /api/seller/resolve-bank`, NGN-only `update-payment-info`, `GET /api/seller/earnings*`, `/api/seller/payouts` (requires verified phone + KYC approval), and `/api/admin/payouts/*`. |
| **Catalogue** | Storage disk fix (`CAT-03`) | ✅ Done | `Category`, `Subcategory`, and `Location` uploads store on `'public'` disk matching `/storage/...` URLs. |
| **Catalogue** | Optional pagination on `/categories` & `/locations` (`CAT-09`) | ⏸️ Deferred | Kept unpaginated to preserve the existing frontend contract; catalogue size does not justify pagination. |
| **Products** | Variants, variant images & inventory (`INV-03`, `INV-06`, `B-02`) | ✅ Done | `ProductResource` includes `variants[]`; variant reads work publicly for active products; variant image upload/delete and non-negative inventory checks are live. |
| **Products** | Marketplace rooms, ratings, sales, filterable ranking (`MKT-01/02/05/08`, `B-13`) | ✅ Done | `ProductListResource` exposes `locations`, `overall_rating`, `active_reviews_count`, `sales_count`; `sort_by=top|trending` combines with all filters; `min_price`/`max_price` evaluate active discounts. |
| **Products** | Publish-time schema & creation guards (`PRD-02/03/04/05`) | ✅ Done | Enforces `is_required` subcategory attributes on publish, disallows `inactive` on create, requires `price > 0`, and caps product images at 10. |
| **Cart & Checkout** | Stock/status checks, availability & DB shipping (`CRT-01/02/03`, `B-03`, `B-04`) | ✅ Done | Cart add/update/transfer reject inactive or over-stock items (`422`, `data.available_stock`), emit `is_available`/`stock_status`/`max_quantity`, and calculate shipping via `shipping_rates` with `free_above`. |
| **Orders & Refunds** | Pagination, Paystack flow, unpaid expiry & refunds (`ORD-04`, `PAY-01`, `B-11`, `B-14`) | ✅ Done | Buyer (`/api/orders`) and seller (`/api/seller/orders`) support `?status=` & pagination; `orders:expire-unpaid` restores expired stock; 24h paid refund request & admin Paystack refund workflow is live. |
| **Reviews** | `ReviewPolicy`, `verified_purchase`, moderation (`REV-04/05/06/07`, `B-09`) | ✅ Done | Author/admin policy enforced, `verified_purchase` derived from delivered orders, `images` normalized as array, `latest_reviews` eager-loaded, and admin moderation endpoint added. |
| **Notifications** | User-wide routes & stock threshold alerts (`NOTIF-02`, `NOTIF-04`, `B-12`) | ✅ Done | Routes live at `/api/notifications/*`, low-stock (`≤ 5`) and out-of-stock (`0`) alerts fire on checkout and stock adjustments, and `action_url` uses `order_number`. |
| **Tests & CI** | Automated PHPUnit suite (`B-15`) & docs cleanup (`D-01`–`D-08`) | ✅ Done | 30 PHPUnit unit & feature tests (212 assertions) running in GitHub Actions CI; legacy docs and Postman files replaced by system specs in `docs/systems/`. |

---

## 2. Admin Access & Frontend Implementation Track

| Area | Item | Status | Summary |
|---|---|---|---|
| **Admin Access** | `superadmin`, `admin`, `staff` RBAC, invitations, mandatory 2FA & audit logs | ✅ Done | Added `permissions`, `permission_role`, `permission_user`, `staff_invitations`, `admin_audit_logs`, `users.is_active` (edited existing migrations), `PermissionMiddleware`, `php artisan admin:bootstrap`, mandatory 2FA for privileged accounts, `/api/admin/staff*`, `/api/admin/permissions`, `/api/auth/invitations/accept`, `/api/admin/audit-logs`, and permission-gated existing admin routes. See [systems/admin.md](systems/admin.md). |
| **Admin API** | Operations queues, disputes & escrow payout automation | ✅ Done | Added `/api/admin/dashboard`, `/api/admin/orders*`, `/api/admin/reviews`, `/api/admin/products*`, `/api/admin/disputes*`, buyer `confirm-delivery` & `dispute`, `pending` escrow holds (`CHECKOUT_ESCROW_HOLD_HOURS`), scheduled `payouts:release-escrow`, and optional `PAYSTACK_AUTO_PAYOUTS` transfer dispatch. See [systems/admin.md](systems/admin.md). |
| **Admin Frontend** | Dedicated admin SPA | ⬜ Open | Build against documented and implemented API contracts (`permissions[]`, `/accept-invite`, 2FA challenge, dashboard, KYC, refunds, payouts, disputes, catalogue, reviews, products, staff management, audit logs). See [systems/admin.md](systems/admin.md). |

The detailed plan is a working checklist. Do not treat proposed roles, permissions, endpoints, or controls as implemented until the corresponding code and tests are complete.

---

## 3. Production Rollout Checklist (Render + Vercel)

- [ ] **Push `production`** to `origin/production` (verify GitHub Actions PHPUnit CI passes).
- [ ] **Set Render environment variables:**
  - `FRONTEND_URL=https://user-frontend-qaudris-projects.vercel.app` (drives CORS, Sanctum stateful domain, email links, and Paystack return redirect).
  - `SESSION_DOMAIN` left unset/null (host-only cookie behind Vercel rewrites).
  - `MAIL_MAILER=brevo`, `BREVO_API_KEY`, `MAIL_FROM_ADDRESS`, `QUEUE_CONNECTION=database`.
  - `PAYSTACK_PUBLIC_KEY`, `PAYSTACK_SECRET_KEY`, `PAYSTACK_CALLBACK_URL`.
  - `SMS_DRIVER=log` (staging) or `SMS_DRIVER=termii` + `TERMII_API_KEY` + `TERMII_SENDER_ID` (production).
- [ ] **Check `shipping_rates` on existing Render DB:** `scripts/00-laravel-deploy.sh` runs `db:seed-if-empty`, which skips seeding if `categories` already has rows. If `shipping_rates` is empty, run once:
  ```bash
  php artisan db:seed --class=ShippingRateSeeder --force
  ```
- [ ] **Enable Laravel Scheduler on Render:** `conf/supervisor/supervisord.conf` runs `php-fpm`, `nginx`, and `queue-worker` without a scheduler. Add a Render Cron Job (every 5 minutes) running:
  ```bash
  php artisan schedule:run
  ```
  *(Runs `orders:expire-unpaid` every 5 minutes plus daily `tokens:prune` and `cart:clean-expired`.)*
- [ ] **End-to-end staging smoke test:** Run Paystack test-card checkout, unpaid order cancellation, 2FA login challenge, seller `/onboard` + `/send-phone-otp`, and admin KYC approve/reject via the Vercel frontend.

---

## 4. Optional Post-MVP Enhancements

| Item | Priority | Notes |
|---|---|---|
| Fresh step-up OTP when changing an existing payout bank account | Post-MVP | Require a fresh SMS OTP or 2FA check before replacing an already-saved `bank_account_number`. |
| WhatsApp OTP fallback for Nigerian carrier DND | Post-MVP | Allow `send-phone-otp` to switch to Termii `channel=whatsapp` as a fallback resend option. |
| Sync `master` branch with `production` | Ops | Fast-forward or merge `production` into `master` if PRs target `master`. |
