# Kafinta API Documentation

Canonical backend-to-frontend contract for the Kafinta marketplace API (Laravel + Sanctum backend hosted on Render, Nuxt SPA hosted on Vercel).

Each domain system owns one specification file under `docs/systems/` so frontend and backend changes stay aligned in one place.

---

## System Index

| System | Document | Scope |
|---|---|---|
| **Auth & Account** | [systems/auth.md](systems/auth.md) | Signup, login, logout, Sanctum sessions, CSRF, email verification, password reset, 2FA challenge, Google OAuth, profile |
| **Sellers, KYC & Payouts** | [systems/sellers.md](systems/sellers.md) | Seller onboarding (`/onboard` & step endpoints), SMS OTP (`send-phone-otp`), Paystack bank lookup/resolve, KYC & admin review, earnings & payouts |
| **Catalogue & Taxonomy** | [systems/catalogue.md](systems/catalogue.md) | Categories, subcategories, rooms (`locations`), attributes, subcategory attribute schemas (`is_required`, `is_filterable`) |
| **Products, Variants & Inventory** | [systems/products.md](systems/products.md) | Public discovery/filtering/ranking, product creation wizard, variants & variant images, discounts, inventory stock & alerts |
| **Cart & Checkout** | [systems/cart-checkout.md](systems/cart-checkout.md) | Guest/authenticated cart, stock availability metadata, guest transfer, shipping methods & thresholds, totals, order placement |
| **Orders, Payments & Refunds** | [systems/orders-payments.md](systems/orders-payments.md) | Buyer orders, seller fulfillment (`/api/seller/orders`), Paystack initialize/verify/callback/webhook, unpaid expiry, refunds |
| **Reviews & Moderation** | [systems/reviews.md](systems/reviews.md) | Product reviews, `verified_purchase`, helpful voting, seller/admin replies, flagging & moderation |
| **Notifications & Email** | [systems/notifications-email.md](systems/notifications-email.md) | In-app notifications (`/api/notifications/*`), preferences, notification types, email queue & Brevo transport |
| **Admin & Staff Access** | [systems/admin.md](systems/admin.md) | Separate admin SPA auth, live operations queues, current API gaps, and planned RBAC/permission-based staff access |

### Project Tracking & Operations
- **[STATUS.md](STATUS.md)** — Completed work, deferred decisions, and deployment/launch checklist.
- **[DEPLOYMENT.md](DEPLOYMENT.md)** — Environment variables, Vercel proxy + Render Sanctum/CORS configuration, queue worker, scheduler cron, Paystack, and SMS setup.

---

## Global API Conventions

### Base URL & Proxy Setup
- Production API prefix: `/api/...` (proxied alongside `/sanctum/*` through Vercel `vercel.json` rewrites so browser cookies remain first-party/same-origin).
- Browser `fetch` / Nuxt `$fetch` requests must include:
  - `credentials: 'include'`
  - `Accept: application/json`
  - `X-Requested-With: XMLHttpRequest`
- Before stateful cookie mutations (`POST`, `PUT`, `PATCH`, `DELETE`), fetch CSRF cookie once via `GET /sanctum/csrf-cookie`.

### Roles & Guards
- Auth middleware on protected routes accepts `auth:sanctum` (and `auth:sanctum,web` on user/product/order routes).
- Role middleware (`role:customer`, `role:seller`, `role:admin`, `role:seller|admin`) checks `users` ↔ `roles` slugs (`customer`, `seller`, `admin`).

### Standard Response Envelopes

**Success (`200` / `201`):**
```json
{
  "success": true,
  "status": "success",
  "status_code": 200,
  "message": "Action succeeded",
  "data": {}
}
```

**Error (`4xx` / `5xx`):**
```json
{
  "success": false,
  "status": "fail",
  "status_code": 422,
  "message": "Human-readable error summary",
  "data": {}
}
```
*(Note: `data` is omitted when empty; cart stock errors populate `data.available_stock` and 2FA errors populate `data.attempts_remaining`.)*

**Structured Field Validation (`422`):**
Used by auth (`UserController`), seller onboarding (`SellerController`), and form endpoints using `respondWithValidationError`:
```json
{
  "success": false,
  "status": "fail",
  "status_code": 422,
  "message": "Validation failed",
  "errors": {
    "email": ["The email field must be a valid email address."]
  }
}
```
*(Some endpoints using Laravel's default `$request->validate()` or `respondWithError($validator->errors(), 422)` may return `errors` directly or inside `message`; frontend helpers should inspect `error.data.errors ?? error.data.message`.)*
