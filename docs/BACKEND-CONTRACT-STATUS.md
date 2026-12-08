# Backend Contract & Audit Status

Consolidated tracker covering:
1. **Part 1 — Frontend Audit & Contract Status** (shareable with the frontend team)
2. **Part 2 — Internal Backend Bugs, Hardening & Documentation Drift**

**Legend:** `✅ Done` (live in codebase) · `⚠️ Partial` (partly implemented; see notes) · `⬜ Not Started`

---

## Part 1 — Frontend Audit & Contract Status

### 1. P0 — Security & Production Proxy

| ID | Item | Status | Notes / Contract Details |
|---|---|---|---|
| `CAT-01` | Gate catalogue CRUD routes behind `role:admin` | ✅ Done | `categories`, `locations`, `subcategories`, `attributes`, and `attributes.values` keep `index`/`show` public and require `auth:sanctum` + `role:admin` for writes (`routes/api.php`). |
| `CAT-02` | Gate `/attributes/subcategory/{id}/attach` behind `role:admin` | ✅ Done | `POST /api/attributes/subcategory/{subcategoryId}/attach` requires `auth:sanctum` + `role:admin`. |
| `ONB-03` | Private KYC document storage & authorized download | ✅ Done | `SellerController::verifyKYC` uploads to private `local` disk; `GET /api/sellers/{seller}/document` streams only to the owning seller or an admin. |
| `A-05` | Gate/remove debug & verification-token routes | ✅ Done | `/api/auth/test-socialite`, `/api/auth/test-google-config`, and `/api/verification-tokens*` are wrapped in `app()->environment('local')`. |
| `ONB-05` | Stop logging KYC payloads / `id_number` | ✅ Done | Raw `$request->all()` and identity fields removed from `SellerController::verifyKYC`. |
| `REV-04` | Fix review delete authorization (`ReviewPolicy`) | ✅ Done | Added `app/Policies/ReviewPolicy.php` allowing author or admin on `update` and `delete`. |
| Proxy / Cookies | Sanctum cookie compatibility behind Vercel rewrites | ✅ Done | `SESSION_DOMAIN` defaults to unset/host-only (`config/session.php`), `config/sanctum.php` auto-registers the host/port from `FRONTEND_URL`, and `docs/environment-setup.md` documents proxy setup. |

### 2. P1 — Money, Stock & Account Integrity

| ID | Item | Status | Notes / Contract Details |
|---|---|---|---|
| `A-01` | Unauthenticated 2FA challenge flow | ⬜ Not Started | `POST /api/user/login` returns `requires_2fa: true` without logging in, while `POST /api/2fa/verify` still requires `auth:sanctum,web`. Needs a short-lived challenge token flow. |
| `PAY-01` | Unpaid order reservation & restock expiry | ⬜ Not Started | `OrderService::createOrder` decrements stock and clears the cart at order creation; abandoned unpaid orders are not automatically expired/restocked yet. |
| `CRT-01 / 02 / 03` | Cart validation & item availability metadata | ✅ Done | `POST /api/cart/items` and `PUT /api/cart/items/{id}` reject inactive products and over-stock requests with `422` (`data.available_stock`). `transferGuestCart` skips inactive items and caps merged quantities to stock. `CartItemResource` now emits `is_available`, `stock_status` (`in_stock` \| `low_stock` \| `out_of_stock` \| `unavailable`), and `max_quantity`. |
| `PRD-02` | Required attributes check on publish | ✅ Done | `POST /api/products/{product}/publish` validates every `is_required` attribute on the subcategory pivot and returns `422` listing missing attribute names. Subcategories with no schema attributes are no longer blocked. |
| `A-06` | Add `email` validation rule on signup | ⬜ Not Started | `UserController::validateUserInfo()` still uses `required\|unique:users` without the `email` rule. |
| `NOTIF-03` | Reliable verification & password-reset mail delivery | ✅ Done | Web container runs a co-located `database` queue worker (`conf/supervisor/supervisord.conf`, `scripts/queue-worker.sh`) with `high,default` priority and Brevo HTTP API transport (`MAIL_MAILER=brevo`). |

### 3. P2 — Missing Backend Contracts Blocking UI Features

| ID | Item | Status | Notes / Contract Details |
|---|---|---|---|
| `SD-01` | Seller earnings & payout API | ⬜ Not Started | No `seller_earnings` or `payouts` tables/endpoints exist yet. |
| `INV-03` | Variants on `ProductResource` & public variant reads | ✅ Done | `GET /api/products/{id}` and `GET /api/products/slug/{slug}` return `variants[]` (price, stock, `is_in_stock`, `images`, `attributes`). Public reads on `GET /api/products/{productId}/variants` and `GET /api/products/variants/{id}` also work for active products (fixed `auth()->user()` null 500). Variant image routes (`POST /api/products/variants/{id}/images`, `DELETE /api/products/variants/{id}/images/{imageId}`) are implemented. |
| `MKT-01` | Include `locations` (rooms) on list items | ✅ Done | `ProductService::searchProducts()` now eager-loads `locations` and `subcategory`, so `GET /api/products` returns `locations: [{ id, name }]`. |
| `MKT-02 / MKT-08` | Rating / review / sales fields on `ProductListResource` | ⬜ Not Started | `ProductListResource` currently includes `active_reviews_count`, but not `overall_rating` or `sales_count`. |
| `MKT-05` | Combine ranking (`top`/`trending`/`featured`) with filters | ⬜ Not Started | `GET /api/products/top`, `/trending`, `/featured` are unfilterable top-10 endpoints; `GET /api/products` supports `sort_by` (`name`, `price`, `created_at`, `updated_at`, `relevance`) without `top`/`trending` ranking. |

### 4. P3 / P4 — Backend Correctness & Hygiene

| ID | Item | Status | Notes / Contract Details |
|---|---|---|---|
| `ORD-04` | Order pagination & status filtering | ⚠️ Partial | `GET /api/orders` supports `?per_page=` (default `15`, clamped `1..100`) and returns `{ orders, pagination }`. Buyer `status` filter and `GET /api/sellers/seller/orders` pagination/filtering are not implemented yet. |
| `ONB-04` | Distinguish submitted vs admin-reviewed KYC state | ✅ Done | `verifyKYC` sets `kyc_status = 'pending'`; admin routes `GET /api/admin/kyc/pending`, `POST /api/admin/kyc/{seller}/approve`, `POST /api/admin/kyc/{seller}/reject` are wired; fixed `Seller::$fillable` mass-assignment bug and updated `GET /api/seller/progress` to return `status` and `rejection_reason` on `kyc_verification`. |
| `ONB-01 / 06 / 13 / 14` | Real phone OTP, multi-file KYC persistence, phone format, category IDs | ⬜ Not Started | `verifyPhone` still checks `"123456"`, `verifyKYC` persists only `documentPaths[0]`, phone format is unchecked, and `business_category` is still a string. |
| `PRD-03 / 04 / 05` | Disallow `inactive` on create, `price > 0`, image cap parity | ⬜ Not Started | `createBasicInfo` still allows `inactive` and `price = 0`; no max image count cap is enforced. |
| `INV-06` | Enforce non-negative stock bounds on adjustments | ✅ Done | `InventoryController` returns `422` if an adjustment would take `stock_quantity` below `0`, and model `adjustStock()` clamps at `0`. |
| `NOTIF-02` | Move notification routes to `/api/notifications/*` | ✅ Done | Moved out of `/api/sellers` prefix to `/api/notifications/*` for all authenticated users. |
| `NOTIF-04` | Invoke `notifyLowStock()` / `notifyOutOfStock()` | ⬜ Not Started | Methods exist in `NotificationService` but are not triggered when stock drops during orders or adjustments. |
| `REV-05 / 06 / 07` | Real `verified_purchase`, `latest_reviews` loading, image shape | ⬜ Not Started | `ReviewResource` still hardcodes `'verified_purchase' => true`. |
| `CAT-03` | Fix storage disk mismatch on taxonomy images | ✅ Done | `CategoryController`, `SubcategoryController`, and `LocationController` now pass `'public'` disk to `storeAs()` so files save to `storage/app/public/...` matching `/storage/...` URLs. |
| `CAT-09` | Optional pagination on `/categories` & `/locations` | ⬜ Not Started | Both currently return full unpaginated lists. |
| `A-09` | Review 30-day remember-me session on unverified signups | ⬜ Not Started | `UserController::register()` still calls `Auth::guard('web')->login($user, true)`. |

---

## Part 2 — Additional Backend & Documentation Audit Items

### 1. Codebase Bugs & Gaps Found

| # | Item | Status | Location & Notes |
|---|---|---|---|
| B-01 | `Seller::$fillable` silently dropped `kyc_status`, `kyc_verified_at`, `kyc_rejection_reason` on approve/reject; `kycReject` also cleared `is_verified` | ✅ Done | Added fields to `app/Models/Seller.php`; updated `SellerController::kycReject` & `getProgress` & `kycPending` (`makeHidden` sensitive fields, `per_page >= 1`). |
| B-02 | `VariantController::index` / `show` crashed with 500 for unauthenticated requests after `9bc29fa` made routes public | ✅ Done | Updated `app/Http/Controllers/VariantController.php` to allow public reads for `active` products and safely check `auth()->user()` for non-active products. |
| B-03 | `ShippingRateSeeder` omitted from `DatabaseSeeder`; `CheckoutController::calculateTotals` & `ShippingRate::allActive` broke when `shipping_rates` was empty | ✅ Done | Added `ShippingRateSeeder` to `DatabaseSeeder.php` and added config fallback when DB has no active rates. |
| B-04 | `CartService::updateCartItemQuantity` & `transferGuestCart` bypassed stock/active-status checks; `CartItemResource` metadata never populated | ✅ Done | Added validation + shared `populateAvailabilityMetadata()` helper in `CartService.php` and `CartController.php`. |
| B-05 | `OrderController::index` & `kycPending` allowed `per_page <= 0` causing 500s | ✅ Done | Clamped `max(1, min(..., 100))`. |
| B-06 | `ProductController::updateBasicInfo` caused 500 on duplicate product name slugs; `show`/`showBySlug` exposed `draft`/`paused`/`denied` products publicly | ✅ Done | Reused `generateUniqueSlug($name, $product->id)` on update and restricted non-active `show`/`showBySlug` views to owner or admin. |
| B-07 | `ProductController::addAttributes`, `uploadImages`, `reviewAndPublish`, and `InventoryController` lack `admin` role bypass despite `role:seller\|admin` middleware | ⬜ Not Started | Align ownership checks with `updateBasicInfo` / `destroy`. |
| B-08 | `EmailService::verifyToken` & `resetPasswordWithToken` rely solely on `Cache` without DB fallback; `verifyCodeOnly` ignores email-change updates | ⬜ Not Started | Add DB lookup fallback (`email_verification_tokens`, `password_reset_tokens`) so tokens survive container restarts/redeploys. |
| B-09 | `ReviewController::flag` lets any single user hide any active review; `reply` allows any user (not just seller/admin) | ⬜ Not Started | Add threshold or admin-only moderation before hiding flagged reviews, and restrict `reply` appropriately. |
| B-10 | `config/cors.php` uses `allowed_origins => ['*']` with `supports_credentials => true` | ⬜ Not Started | Scope `allowed_origins` to `FRONTEND_URL`, `ADMIN_URL`, and local dev origins once verified with Vercel deployment. |
| B-11 | `SellerOrderController` routes sit at `/api/sellers/seller/orders/*` (double prefix) and `index()` is unpaginated | ⬜ Not Started | Keep `/api/sellers/seller/orders` or alias `/api/seller/orders` in coordination with frontend. |
| B-12 | `NotificationService` emits numeric `/orders/{$order->id}` in `action_url` instead of `order_number` | ⬜ Not Started | `app/Services/NotificationService.php` lines 124, 171, 199. |
| B-13 | `ProductService::searchProducts` `min_price`/`max_price` ignores active discounts; `LocationController::categoriesForLocation` has a redundant query + N+1 loop | ⬜ Not Started | Performance/accuracy cleanup. |
| B-14 | Refunds (`OrderService::cancelOrder` still blocks paid orders) & Payouts/Earnings | ⬜ Not Started | Deferred MVP features from `docs/BACKLOG.md` items 6 & 7. |
| B-15 | Missing automated test suite (`tests/` directory does not exist) | ⬜ Not Started | `phpunit.xml` and `composer.json` are configured, but no PHPUnit tests exist yet. |

### 2. Documentation & Postman Drift

| # | Document | Status | Discrepancy |
|---|---|---|---|
| D-01 | `docs/BACKLOG.md` | ✅ Done | Fixed contradicting `✅ Done` headings on items 6 (Refunds) and 7 (Payouts) to `⬜ Not started` and linked this file. |
| D-02 | `docs/API-QUICK-REFERENCE.md`, `docs/FRONTEND-GUIDE.md`, `docs/frontend-api-guide.md` | ⬜ Not Started | Lists nonexistent endpoints (`/api/password/forgot`, `/api/password/reset/token`, `/api/cart/add`, `/api/cart/clear`, `/api/checkout` with Stripe) and wrong payload fields (`name`/`password_confirmation` on signup, `login` on login, `sort_order` instead of `sort_direction`, `{id}` instead of `{orderNumber}`). |
| D-03 | `docs/systems/dashboard/frontend.md` | ⬜ Not Started | References nonexistent `GET /api/reviews?user_id=...`, wrong path `/api/seller/orders?per_page=5`, and `per_page=5` on `/api/products/my-products` (hardcoded to `10`). |
| D-04 | `docs/systems/cart-api.md` & `docs/systems/cart-frontend.md` | ⬜ Not Started | Shows outdated `totals` keys (`subtotal/tax/shipping/total` vs `total_price/item_count/total_quantity`), wrong `201` on add-to-cart (returns `200`), and assigns `CartItemResource` to `this.cart`. |
| D-05 | `docs/systems/top-products-api.md` | ⬜ Not Started | Shows outdated response fields (`average_rating`, `user.seller`, `description`) instead of `ProductListResource`, and omits `GET /api/products/trending`. |
| D-06 | `docs/TWO_FACTOR_AUTHENTICATION.md` | ⬜ Not Started | Lines 465–558 duplicate lines 249–463; `2fa/verify` login flow doesn't reflect the current auth guard issue. |
| D-07 | `docs/FRONTEND-ORDER-PAYMENT-GUIDE.md` & `docs/PAYSTACK-SETUP.md` | ⬜ Not Started | `GET /api/orders` now returns `{ orders, pagination }`; `ShippingRate` supports DB `free_above`; `PAYSTACK-SETUP.md` still mentions folded migration. |
| D-08 | `docs/P0-SECURITY-BRIEF.md` & `postman/kafinta-auth-tests.json` | ⬜ Not Started | `P0-SECURITY-BRIEF.md` is untracked despite all 6 findings being committed; `kafinta-auth-tests.json` hits removed/wrong routes (`/api/debug/cookie-settings`, `/api/simulated-emails`, `/api/user/profile/picture`, `POST /api/user/profile`). |
