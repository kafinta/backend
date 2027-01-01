# Admin & Staff Access System

Canonical contract for Kafinta's separate admin SPA, currently implemented admin operations, and the planned evolution from a single `admin` role to permission-based individual staff accounts.

**Source files:** [RoleMiddleware.php](../../app/Http/Middleware/RoleMiddleware.php), [Role.php](../../app/Models/Role.php), [User.php](../../app/Models/User.php), [RoleSeeder.php](../../database/seeders/RoleSeeder.php), [SellerController.php](../../app/Http/Controllers/SellerController.php), [RefundController.php](../../app/Http/Controllers/RefundController.php), [PayoutController.php](../../app/Http/Controllers/PayoutController.php), [ReviewController.php](../../app/Http/Controllers/ReviewController.php)

---

## Application Boundary & Auth

The Laravel app is an API backend with no built-in admin web interface. Build the admin UI as a separate SPA configured via `ADMIN_URL` on the backend (included automatically by `config/cors.php`; see [DEPLOYMENT.md](../DEPLOYMENT.md)).

### Sanctum Cookie Flow (Current)
1. Call `GET /sanctum/csrf-cookie` before the first state-changing request; refresh when the session or CSRF cookie expires.
2. Send `credentials: 'include'`, `Accept: application/json`, and `X-Requested-With: XMLHttpRequest` on all requests.
3. Sign in via `POST /api/user/login`; complete `POST /api/2fa/challenge` when `data.requires_2fa` is `true`.
4. Fetch `GET /api/user/profile` to inspect `roles`. With the current API, gate navigation to users holding the `admin` role.
5. Sign out via `POST /api/user/logout`.

Frontend role checks are UX only. The backend remains authoritative (`401` unauthenticated, `403` forbidden via `RoleMiddleware`). Detailed auth payloads live in [auth.md](auth.md).

---

## Currently Implemented Admin Endpoints (`auth:sanctum`, `role:admin`)

### Operations Queues
| Screen | Endpoints | Notes |
|---|---|---|
| **Seller KYC** | `GET /api/admin/kyc/pending`, `GET /api/sellers/{seller}/document?index=0\|1`, `POST /api/admin/kyc/{seller}/approve`, `POST /api/admin/kyc/{seller}/reject` | Private `local` disk files; fetch via authenticated download route. See [sellers.md](sellers.md). |
| **Refunds** | `GET /api/admin/refunds/pending`, `POST /api/admin/refunds/{refund}/approve`, `POST /api/admin/refunds/{refund}/reject` | Approval triggers Paystack refund. Rejection requires `reason`. See [orders-payments.md](orders-payments.md). |
| **Payouts** | `GET /api/admin/payouts/pending`, `POST /api/admin/payouts/{payout}/process`, `POST /api/admin/payouts/{payout}/complete`, `POST /api/admin/payouts/{payout}/fail` | Consequential financial actions; failure requires `reason`. See [sellers.md](sellers.md). |

### Catalogue & Taxonomy
- Reads are public; all writes (`POST`, `PUT`, `PATCH`, `DELETE`) on `categories`, `locations`, `subcategories`, `attributes`, `attributes.values`, and `POST /api/attributes/subcategory/{subcategoryId}/attach` require `role:admin`. See [catalogue.md](catalogue.md).

### Review Moderation
- `POST /api/admin/reviews/{id}/moderate` sets `status` to `active`, `flagged`, or `removed`. See [reviews.md](reviews.md).

### Response & UI Handling
- Queue endpoints are paginated; read pagination metadata per endpoint.
- Review endpoints return raw payloads without the `{ success, data }` envelope.
- Handle `422` field errors via `error.data.errors ?? error.data.message`.
- Do not optimistically mark financial actions (`refunds`, `payouts`) complete before server confirmation.
- Provide loading, empty, error, retry, and confirmation states for every queue and mutation.

### Current API Gaps
These are **not** currently implemented in the backend:
- Dashboard metrics / consolidated operations summary.
- Admin/staff invitations, user access management, or global order search/detail.
- Flagged-review listing/moderation queue endpoint.
- Platform-wide product listing/moderation API (existing product/inventory routes are seller-oriented).

---

## Accounts & Access Model

### Current Baseline
- Roles in `roles` table: `customer`, `seller`, `admin` (public signup assigns `customer`).
- Users can hold multiple roles; `RoleMiddleware` checks exact pipe-separated role slugs (`role:seller|admin`).
- No `superadmin`, permission catalog, invitation flow, session revocation API, or audit log table exists yet.

### Target Model (Planned — Not Yet Implemented)
- **Individual accounts only:** No shared credentials for platform owner, client CEO, staff/support, or marketplace users.
- **Separation of platform ownership vs business administration:**
  - `superadmin`: platform owner/operator account for platform-wide setup and recovery (never assignable via public signup or business admin APIs).
  - `admin`: client business administrator (e.g., CEO) managing business operations and staff within granted authority.
  - Staff/support accounts: least-privilege permission bundles (support, finance, catalogue).
- **Explicit permissions over implicit rank:** Assign capabilities via explicit permission identifiers (`users.manage`, `orders.view`, `support.manage`, `kyc.review`, `refunds.review`, `payouts.process`, `payouts.complete`, `catalogue.manage`, `products.moderate`, `reviews.moderate`).
- **Staff lifecycle & audit:** Invite named person → accept & set credentials → change assigned access → deactivate & revoke active sessions (preserving historical references, never hard-deleting actors). Append-only audit records for privileged actions and access changes (never logging passwords, OTPs, tokens, or private KYC contents).

---

## Open Decisions & Phased Implementation Plan

> Track high-level status in [STATUS.md](../STATUS.md). Unchecked items below are not implemented yet.

### Decisions to Confirm First
- [ ] **Deployment scope:** Single Kafinta marketplace (one client business) or multi-tenant (multiple independently administered businesses requiring org scoping)?
- [ ] **Permission matrix:** Finalize which capabilities belong to `superadmin`, business `admin` (CEO), support, finance, and catalogue staff.
- [ ] **Financial separation:** Can one authorized finance/admin user both initiate and complete a payout/refund, or is a second approver required?
- [ ] **Admin 2FA policy:** Require 2FA for `superadmin` and business `admin` only, or for all staff with sensitive permissions?

### Phases
1. **Define & test the access model** — Finalize permission matrix, `superadmin` vs business `admin` trust boundary, scoping, and `401`/`403` specs.
2. **Backend authorization foundation** — Add `permissions` + role-permission pivot migrations, middleware/policy helpers, idempotent seeders, migrate `role:admin` routes deliberately, and add privilege-escalation tests.
3. **Bootstrap & privileged account security** — Secure one-time `superadmin` bootstrap, enforce agreed MFA policy, and guard against removing the last active `superadmin`/`admin`.
4. **Staff account lifecycle** — APIs to invite, accept, assign/revoke allowed roles/permissions, list staff, deactivate/reactivate, and revoke active sessions (preserving actor history).
5. **Audit & sensitive operations** — Append-only audit log for privileged actions and access changes (no secrets in logs); enforce confirmation / second-approver rules if selected.
6. **Admin API & frontend delivery** — Publish new endpoints in system docs, build dashboard/global orders/flagged-reviews/product moderation APIs if approved, build the admin SPA starting with KYC, refunds, payouts, and catalogue, and verify `ADMIN_URL` + Sanctum cookies in staging.
7. **Acceptance & rollout** — Verify least-privilege boundaries, session revocation on deactivation, audit attribution, and end-to-end staging tests.
