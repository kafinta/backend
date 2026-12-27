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
| `A-01` | Unauthenticated 2FA challenge flow | ✅ Done | `POST /api/user/login` returns `challenge_token` alongside `requires_2fa: true` when 2FA is enabled; public throttled `POST /api/2fa/challenge` verifies the 6-digit email code (or single-use recovery code) and establishes the session. (`POST /api/2fa/verify` remains for already-authenticated sessions.) |
| `PAY-01` | Unpaid order reservation & restock expiry | ✅ Done | Added `orders:expire-unpaid` command (`App\Console\Commands\ExpireUnpaidOrders`) & `OrderService::expireUnpaidOrders()`, scheduled every 5 minutes in `app/Console/Kernel.php` with `CHECKOUT_UNPAID_ORDER_EXPIRY_MINUTES` (default `30`), cancelling expired `pending` unpaid orders and restoring stock. |
| `CRT-01 / 02 / 03` | Cart validation & item availability metadata | ✅ Done | `POST /api/cart/items` and `PUT /api/cart/items/{id}` reject inactive products and over-stock requests with `422` (`data.available_stock`). `transferGuestCart` skips inactive items and caps merged quantities to stock. `CartItemResource` now emits `is_available`, `stock_status` (`in_stock` \| `low_stock` \| `out_of_stock` \| `unavailable`), and `max_quantity`. |
| `PRD-02` | Required attributes check on publish | ✅ Done | `POST /api/products/{product}/publish` validates every `is_required` attribute on the subcategory pivot and returns `422` listing missing attribute names. Subcategories with no schema attributes are no longer blocked. |
| `A-06` | Add `email` validation rule on signup | ✅ Done | `UserController::validateUserInfo()` now validates email format and uniqueness. |
| `NOTIF-03` | Reliable verification & password-reset mail delivery | ✅ Done | Web container runs a co-located `database` queue worker (`conf/supervisor/supervisord.conf`, `scripts/queue-worker.sh`) with `high,default` priority and Brevo HTTP API transport (`MAIL_MAILER=brevo`). |

### 3. P2 — Missing Backend Contracts Blocking UI Features

| ID | Item | Status | Notes / Contract Details |
|---|---|---|---|
| `SD-01` | Seller earnings & payout API | ✅ Done | `seller_earnings` and `payouts` tables, `PayoutService`, and `PayoutController` implemented. Delivering an order item records seller earnings (10% configurable platform fee). Seller endpoints: `GET /api/seller/earnings`, `GET /api/seller/earnings/summary`, `GET /api/seller/payouts`, `POST /api/seller/payouts` (requires verified phone + approved KYC + bank details), `GET /api/seller/banks`, `POST /api/seller/resolve-bank`. Admin endpoints: `GET /api/admin/payouts/pending`, `POST /api/admin/payouts/{payout}/process|complete|fail`. |
| `INV-03` | Variants on `ProductResource` & public variant reads | ✅ Done | `GET /api/products/{id}` and `GET /api/products/slug/{slug}` return `variants[]` (price, stock, `is_in_stock`, `images`, `attributes`). Public reads on `GET /api/products/{productId}/variants` and `GET /api/products/variants/{id}` also work for active products (fixed `auth()->user()` null 500). Variant image routes (`POST /api/products/variants/{id}/images`, `DELETE /api/products/variants/{id}/images/{imageId}`) are implemented. |
| `MKT-01` | Include `locations` (rooms) on list items | ✅ Done | `ProductService::searchProducts()` now eager-loads `locations` and `subcategory`, so `GET /api/products` returns `locations: [{ id, name }]`. |
| `MKT-02 / MKT-08` | Rating / review / sales fields on `ProductListResource` | ✅ Done | `ProductService::searchProducts()` and `ProductController::getRankedProducts()` pre-aggregate `overall_rating`, `active_reviews_count` (top-level active reviews), and `sales_count` in SQL and expose them on `ProductListResource` without N+1 queries. |
| `MKT-05` | Combine ranking (`top`/`trending`/`featured`) with filters | ✅ Done | `GET /api/products` now supports `sort_by=top` and `sort_by=trending` alongside `is_featured`, `category_id`, `location_id`, `subcategory_id`, price, and attribute filters. |

### 4. P3 / P4 — Backend Correctness & Hygiene

| ID | Item | Status | Notes / Contract Details |
|---|---|---|---|
| `ORD-04` | Order pagination & status filtering | ✅ Done | `GET /api/orders` supports `?per_page=` (`1..100`, default `15`) and `?status=`. `GET /api/seller/orders` (and legacy `/api/sellers/seller/orders`) supports `?status=` and optional `?per_page=`. |
| `ONB-04` | Distinguish submitted vs admin-reviewed KYC state & onboarding flow | ✅ Done | `verifyKYC` sets `kyc_status = 'pending'`; admin routes `GET /api/admin/kyc/pending`, `POST /api/admin/kyc/{seller}/approve`, `POST /api/admin/kyc/{seller}/reject` are wired. Added consolidated `POST /api/seller/onboard` (with `city`, `state`, `years_in_business`), Paystack bank lookup/resolution (`/api/seller/banks`, `/api/seller/resolve-bank`), NGN-only `update-payment-info`, structured `errors` validation across `SellerController`, and `is_verified` + `payout_eligible` gating until KYC approval (`GET /api/seller/progress`). |
| `ONB-06 / ONB-13` | Multi-file KYC persistence & phone format validation | ✅ Done | Added `sellers.id_documents` JSON column; `verifyKYC` accepts single or up to 2 files and stores all paths (`downloadDocument` accepts `?index=0|1`). `verifyPhone` validates phone format (`min:7`, `max:20`, phone regex). |
| `ONB-14` | Align `business_category` with `categories` | ✅ Done | Added `sellers.business_category_id` FK migration with backfill; `POST /api/seller/update-profile` accepts `business_category_id` or a matching category name/slug/id in `business_category`, syncing both fields and exposing `category`. |
| `ONB-01` | Real phone OTP delivery (`verifyPhone`) | ✅ Done | Added `SmsOtpService` (`log` driver for local/staging + `termii` driver for production), `POST /api/seller/send-phone-otp` (throttled), hashed 6-digit OTP verification with attempt limits in `POST /api/seller/verify-phone`, and Option C gating: phone OTP is optional for store activation but required before bank payout setup (`/api/seller/update-payment-info`) or withdrawals (`/api/seller/payouts`). |
| `PRD-03` | Disallow `inactive` on create | ✅ Done | `POST /api/products/basic-info` now accepts only `draft` or `active` statuses. |
| `PRD-04` | Require product price greater than zero | ✅ Done | Product create and update validation now reject prices of zero or less. |
| `PRD-05` | Enforce image cap across product upload endpoints | ✅ Done | Product creation, update, and direct upload now enforce the shared 10-image-per-product maximum, including existing images and requested deletions. |
| `INV-06` | Enforce non-negative stock bounds on adjustments | ✅ Done | `InventoryController` returns `422` if an adjustment would take `stock_quantity` below `0`, and model `adjustStock()` clamps at `0`. |
| `NOTIF-02` | Move notification routes to `/api/notifications/*` | ✅ Done | Moved out of `/api/sellers` prefix to `/api/notifications/*` for all authenticated users. |
| `NOTIF-04` | Invoke `notifyLowStock()` / `notifyOutOfStock()` | ✅ Done | Added `InventoryService::notifyIfThresholdCrossed()` and wired `notifyLowStock()` (≤ 5) and `notifyOutOfStock()` (0) into `OrderService::createOrder()` and `InventoryController` / `InventoryService` stock adjustments. |
| `REV-05 / 06 / 07` | Real `verified_purchase`, `latest_reviews` loading, image shape | ✅ Done | `ReviewResource` and `ProductResource::latest_reviews` derive `verified_purchase` from delivered orders (precomputed in bulk on index/detail queries) and normalize `images` to an array (`[]` when empty); `ProductController::show`/`showBySlug` eager-load top-3 active parent reviews and top-level `active_reviews_count`. |
| `CAT-03` | Fix storage disk mismatch on taxonomy images | ✅ Done | `CategoryController`, `SubcategoryController`, and `LocationController` now pass `'public'` disk to `storeAs()` so files save to `storage/app/public/...` matching `/storage/...` URLs. |
| `CAT-09` | Optional pagination on `/categories` & `/locations` | ⬜ Deferred | Kept unpaginated to preserve the existing frontend response contract; expected catalogue size does not justify pagination. |
| `A-09` | Drop 30-day remember-me on unverified signups | ✅ Done | `UserController::register()` now calls `Auth::guard('web')->login($user, false)` so new users stay signed in for a normal session without a persistent remember-me cookie. |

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
| B-07 | `ProductController::addAttributes`, `uploadImages`, `reviewAndPublish`, and `InventoryController` lack `admin` role bypass despite `role:seller\|admin` middleware | ✅ Done | Added `!auth()->user()->hasRole('admin')` bypasses consistently across `ProductController` and `InventoryController`. |
| B-08 | `EmailService::verifyToken` & `resetPasswordWithToken` rely solely on `Cache` without DB fallback; `verifyCodeOnly` ignores email-change updates | ✅ Done | Added DB fallback to `email_verification_tokens` & `password_reset_tokens`, cached `verification_code_{code}`, and applied pending email updates in `verifyToken` & `verifyCodeOnly`. |
| B-09 | `ReviewController::flag` lets any single user hide any active review; `reply` allows any user (not just seller/admin) | ✅ Done | `reply()` restricted to product seller, review author, or admin; non-admin `flag()` records `flagged_by`/`flag_reason` without hiding active reviews; added `POST /api/admin/reviews/{id}/moderate`. |
| B-10 | `config/cors.php` uses `allowed_origins => ['*']` with `supports_credentials => true` | ✅ Done | Updated `config/cors.php` to derive `allowed_origins` from `CORS_ALLOWED_ORIGINS` or `FRONTEND_URL` / `ADMIN_URL` / `APP_URL`, plus optional `CORS_ALLOWED_ORIGIN_PATTERNS`. |
| B-11 | `SellerOrderController` routes sit at `/api/sellers/seller/orders/*` (double prefix) and `index()` is unpaginated | ✅ Done | Added `/api/seller/orders/*` alias routes (keeping `/api/sellers/seller/orders/*` for compatibility), `?status=` filter, and optional `?per_page=` pagination. |
| B-12 | `NotificationService` emits numeric `/orders/{$order->id}` in `action_url` instead of `order_number` | ✅ Done | Updated buyer notification `action_url` in `NotificationService.php` to `/orders/{$order->order_number}`. |
| B-13 | `ProductService::searchProducts` `min_price`/`max_price` ignores active discounts; `LocationController::categoriesForLocation` has a redundant query + N+1 loop | ✅ Done | Replaced `LocationController::categoriesForLocation` with a single grouped query and updated `min_price`/`max_price` filtering and `price_range` metadata in `ProductService` to evaluate active fixed/percent discounts via portable SQL. |
| B-14 | Refunds (`OrderService::cancelOrder` still blocks paid orders) & Payouts/Earnings | ✅ Done | Implemented `refunds`, `seller_earnings`, and `payouts` migrations, services, Paystack refund integration, buyer/seller/admin endpoints (`POST /api/orders/{orderNumber}/refund`, `/api/admin/refunds/*`, `/api/seller/earnings*`, `/api/seller/payouts`, `/api/admin/payouts/*`). |
| B-15 | Missing automated test suite (`tests/` directory does not exist) | ✅ Done | Enabled SQLite `:memory:` in `phpunit.xml` and added PHPUnit unit & feature tests in `tests/Unit/` and `tests/Feature/` (`php artisan test`). |
| B-16 | `JsonExceptionHandlerTrait::respondWithError` treated 3rd arg as HTTP `$headers` instead of JSON `$data` | ✅ Done | Updated `respondWithError($message, $statusCode, $data = [], $headers = [])` so `available_stock`, `validation_errors`, and `attempts_remaining` serialize in `data`. |

### 2. Documentation & Postman Drift

| # | Document | Status | Discrepancy |
|---|---|---|---|
| D-01 | `docs/BACKLOG.md` | ✅ Done | Fixed contradicting `✅ Done` headings on items 6 (Refunds) and 7 (Payouts) to reflect real completion and linked this file. |
| D-02 | `docs/API-QUICK-REFERENCE.md`, `docs/FRONTEND-GUIDE.md`, `docs/frontend-api-guide.md` | ✅ Done | Updated signup/login/2FA challenge/password reset/profile/cart/checkout/order/notification/seller endpoints & payloads to match `routes/api.php`. |
| D-03 | `docs/systems/dashboard/frontend.md` | ✅ Done | Removed nonexistent `GET /api/reviews?user_id=...`, updated `/api/seller/orders`, added `/api/seller/earnings/summary`, and fixed `my-products` note. |
| D-04 | `docs/systems/cart-api.md` & `docs/systems/cart-frontend.md` | ✅ Done | Updated `totals` keys, `200` status on add-to-cart, `422` availability `data.available_stock`, `CartItemResource` availability fields, and `cart-frontend.md` store methods. |
| D-05 | `docs/systems/top-products-api.md` | ✅ Done | Aligned JSON payload with `ProductListResource` and documented `GET /api/products/trending`. |
| D-06 | `docs/TWO_FACTOR_AUTHENTICATION.md` | ✅ Done | Removed duplicate bottom half and documented `challenge_token` + `POST /api/2fa/challenge`. |
| D-07 | `docs/FRONTEND-ORDER-PAYMENT-GUIDE.md` & `docs/PAYSTACK-SETUP.md` | ✅ Done | Updated paginated `GET /api/orders`, refund endpoint, `/api/seller/orders`, `ShippingRate` `free_above`, and `FRONTEND_URL` fallback. |
| D-08 | `docs/P0-SECURITY-BRIEF.md` & `postman/kafinta-auth-tests.json` | ⚠️ Partial | Fixed `postman/kafinta-auth-tests.json` dead routes/methods; `docs/P0-SECURITY-BRIEF.md` remains untracked; `kafinta-onboarding-tests.json` and `kafinta-product-tests.json` still use legacy paths. |
