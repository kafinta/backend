# Admin & Staff Access System

Canonical contract for Kafinta's separate admin SPA, permission-based staff access (`superadmin`, `admin`, `staff` with direct per-user permissions), staff invitations, mandatory privileged 2FA, audit logs, and admin operations queues.

**Source files:** [AdminStaffController.php](../../app/Http/Controllers/AdminStaffController.php), [PermissionMiddleware.php](../../app/Http/Middleware/PermissionMiddleware.php), [RoleMiddleware.php](../../app/Http/Middleware/RoleMiddleware.php), [Permission.php](../../app/Models/Permission.php), [StaffInvitation.php](../../app/Models/StaffInvitation.php), [AdminAuditLog.php](../../app/Models/AdminAuditLog.php), [BootstrapSuperAdmin.php](../../app/Console/Commands/BootstrapSuperAdmin.php), [PermissionSeeder.php](../../database/seeders/PermissionSeeder.php)

---

## Application Boundary & Auth

The Laravel app is an API backend with no built-in admin web interface. Build the admin UI as a separate SPA configured via `ADMIN_URL` on the backend (included automatically by `config/cors.php`; see [DEPLOYMENT.md](../DEPLOYMENT.md)).

### Sanctum Cookie & Mandatory 2FA Flow
1. Call `GET /sanctum/csrf-cookie` before the first state-changing request.
2. Send `credentials: 'include'`, `Accept: application/json`, and `X-Requested-With: XMLHttpRequest` on all requests.
3. Sign in via `POST /api/user/login`. **2FA is mandatory** for `superadmin`, `admin`, and `staff` accounts (auto-enabled on login if missing; `POST /api/2fa/disable` returns `403` for privileged accounts). Complete `POST /api/2fa/challenge` with `challenge_token` and the 6-digit email code (or recovery code).
4. Fetch `GET /api/user/profile` to read `roles`, `permissions[]`, `is_active`, and `two_factor_enabled`. Drive navigation and button visibility from `permissions[]`.
5. Sign out via `POST /api/user/logout`.

Frontend checks are UX only. The backend enforces every rule via `auth:sanctum` and `permission:<slug>` (`401` unauthenticated, `403` forbidden or deactivated account). Detailed auth payloads live in [auth.md](auth.md).

---

## Access Model (Single-Tenant Marketplace)

- **`superadmin`** — platform owner/operator; created only via `php artisan admin:bootstrap` (never via public signup or API). Holds all permissions and cannot be modified or deactivated by business `admin`.
- **`admin`** — client business administrator (e.g. CEO); holds all business-operational permissions + `users.manage` for `staff`, cannot create/modify `superadmin`, and cannot grant permissions they do not hold.
- **`staff`** — individual invited account with **zero** default role permissions; receives explicit per-user permissions directly via `permission_user`.
- **`seller` / `customer`** — marketplace accounts.

### Permission Catalog (`PermissionSeeder`)
`users.manage`, `catalogue.manage`, `products.moderate`, `orders.view`, `kyc.review`, `refunds.review`, `payouts.manage`, `reviews.moderate`, `conflicts.resolve`, `audit.view`.

---

## Implemented Admin & Staff Endpoints (`auth:sanctum`)

### Staff Lifecycle & Audit
| Method | Path | Permission / Auth | Purpose |
|---|---|---|---|
| `GET` | `/api/admin/permissions` | `users.manage` | List permissions the caller is allowed to assign |
| `GET` | `/api/admin/staff` | `users.manage` | Paginated privileged accounts (`superadmin`, `admin`, `staff`) + `pending_invitations` |
| `POST` | `/api/admin/staff/invitations` | `users.manage` | Invite named staff (`{ name, email, permissions[] }`, 7-day hashed token) |
| `DELETE` | `/api/admin/staff/invitations/{invitation}` | `users.manage` | Revoke pending invitation |
| `POST` | `/api/auth/invitations/accept` | Public (`6/min`) | Accept invitation (`{ token, username?, password, password_confirmation }`); creates `staff` with mandatory 2FA & returns 8 `recovery_codes` |
| `PATCH` | `/api/admin/staff/{user}/access` | `users.manage` | Replace direct `permissions[]` on a staff member |
| `POST` | `/api/admin/staff/{user}/deactivate` | `users.manage` | Set `is_active = false` and immediately revoke Sanctum tokens, DB sessions, and remember token |
| `POST` | `/api/admin/staff/{user}/reactivate` | `users.manage` | Re-enable deactivated account |
| `GET` | `/api/admin/audit-logs` | `audit.view` | Paginated append-only audit logs (`?action=`, `?actor_id=`, `?outcome=`, `?target_type=`) |

### Operations Queues
| Screen | Endpoints | Permission | Notes |
|---|---|---|---|
| **Dashboard** | `GET /api/admin/dashboard` | Any admin permission | Consolidated queue counts, orders, revenue, sellers, customers |
| **Global Orders** | `GET /api/admin/orders`, `GET /api/admin/orders/{orderNumber}` | `orders.view` | Paginated search (`?search=`, `?status=`, `?paid=`) and full detail with refunds/disputes |
| **Seller KYC** | `GET /api/admin/kyc/pending`, `GET /api/sellers/{seller}/document?index=0\|1`, `POST /api/admin/kyc/{seller}/approve`, `POST /api/admin/kyc/{seller}/reject` | `kyc.review` | Private `local` disk files; fetch via authenticated download route. See [sellers.md](sellers.md). |
| **Products** | `GET /api/admin/products`, `POST /api/admin/products/{product}/moderate` | `products.moderate` | Platform-wide listing (`?status=`, `?search=`, `?is_featured=`) and moderation (`active\|paused\|denied`, `denial_reason`, `is_featured`). See [products.md](products.md). |
| **Disputes** | `GET /api/admin/disputes`, `POST /api/admin/disputes/{dispute}/resolve` | `conflicts.resolve` | Buyer/seller conflict queue; resolve via `resolved_release`, `resolved_refund`, or `closed` (`resolution_note` required). |
| **Refunds** | `GET /api/admin/refunds/pending`, `POST /api/admin/refunds/{refund}/approve`, `POST /api/admin/refunds/{refund}/reject` | `refunds.review` | Approval triggers Paystack refund and voids pending escrow earnings. Rejection requires `reason`. See [orders-payments.md](orders-payments.md). |
| **Payouts** | `GET /api/admin/payouts/pending`, `POST /api/admin/payouts/{payout}/process`, `POST /api/admin/payouts/{payout}/complete`, `POST /api/admin/payouts/{payout}/fail` | `payouts.manage` | Escrow holds earnings post-delivery; optional Paystack Transfer automation via `PAYSTACK_AUTO_PAYOUTS=true`. See [sellers.md](sellers.md). |
| **Catalogue** | `POST/PUT/PATCH/DELETE` on `categories`, `locations`, `subcategories`, `attributes`, `attributes.values`, and `POST /api/attributes/subcategory/{id}/attach` | `catalogue.manage` | Reads remain public. See [catalogue.md](catalogue.md). |
| **Reviews** | `GET /api/admin/reviews`, `POST /api/admin/reviews/{id}/moderate` | `reviews.moderate` | Paginated queue (`?flagged_only=1`, `?status=`) and moderation (`active\|flagged\|removed`). See [reviews.md](reviews.md). |

---

## Escrow & Automated Payouts
- **Hold on delivery:** `PayoutService::recordOrderItemEarning()` records `SellerEarning` as `pending` with `available_at = now()->addHours(CHECKOUT_ESCROW_HOLD_HOURS)` (default `48` hours).
- **Early release:** Buyers can call `POST /api/orders/{orderNumber}/confirm-delivery` to accept an order and release held earnings immediately when no refund/dispute is open.
- **Dispute/refund hold:** Buyers can call `POST /api/orders/{orderNumber}/dispute` (`{ reason }`); open disputes and pending refunds block both early and scheduled escrow release.
- **Scheduled auto-release:** `php artisan payouts:release-escrow` runs `everyFifteenMinutes()` in `app/Console/Kernel.php` and moves mature, undisputed `pending` earnings to `available`.
- **Optional Paystack Transfers:** Setting `PAYSTACK_AUTO_PAYOUTS=true` automatically creates a transfer recipient and initiates a Paystack Transfer on `POST /api/seller/payouts`, moving payouts to `processing` (or storing `failure_reason` for manual review on error).

---

## CLI Bootstrap
Run once in production/staging to create the initial platform owner:
```bash
php artisan admin:bootstrap --email=owner@yourdomain.com --username=owner
```
*(Prompts for password securely if `--password` is omitted and prints the 8 2FA recovery codes once.)*

---

## Frontend Integration Notes
1. Gate admin routes and sidebar links on `user.permissions.includes(...)` from `GET /api/user/profile`.
2. Build an `/accept-invite?token=...` screen for `POST /api/auth/invitations/accept` and display the returned `recovery_codes` once before redirecting to login.
3. On `403`, show an insufficient-permission message (or force sign-out if deactivated).
4. Treat financial mutations (`refunds`, `payouts`) as server-confirmed state transitions; never optimistically mark them complete.
