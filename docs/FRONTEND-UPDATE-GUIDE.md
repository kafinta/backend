# Frontend Integration Update Guide

This document summarizes all recent backend changes shipped on `production`, updated API contracts, and step-by-step integration instructions for the Nuxt/Vercel frontend.

For the full item-by-item tracking table (including open/upcoming backend work), see [BACKEND-CONTRACT-STATUS.md](BACKEND-CONTRACT-STATUS.md).

---

## 1. Proxy, Auth & Cookie Setup (Vercel + Render)

- **Host-only session cookies:** `SESSION_DOMAIN` is unset by default on Render, and `config/sanctum.php` automatically adds the host/port from `FRONTEND_URL` to `sanctum.stateful`.
- **Paystack return redirect:** Uses `FRONTEND_URL` by default (unless overridden by `PAYSTACK_FRONTEND_URL`). After payment, Paystack callback redirects to:
  ```text
  {FRONTEND_URL}/{username}/buying/payment?status=success|failed&reference=KAF-ORD...&order=ORD...
  ```
- **Frontend steps:**
  1. Proxy `/api/*` and `/sanctum/*` through Vercel (`vercel.json` rewrites) so requests are same-origin for cookies.
  2. Always send `credentials: 'include'` and `Accept: application/json`, `X-Requested-With: XMLHttpRequest`.
  3. On the payment result route, always call `GET /api/payments/verify?reference=...` to confirm payment status rather than trusting query parameters alone.

---

## 2. Notifications (`/api/notifications/*`)

Notification routes moved out of `/api/sellers/notifications/*` to `/api/notifications/*` so all authenticated buyers and sellers can access them.

**Updated endpoints:**
```http
GET    /api/notifications
GET    /api/notifications/unread-count
POST   /api/notifications/{id}/read
POST   /api/notifications/mark-all-read
DELETE /api/notifications/{id}
GET    /api/notifications/preferences
PUT    /api/notifications/preferences
```

**Frontend steps:**
1. Replace any `/api/sellers/notifications*` calls with `/api/notifications*`.
2. Render the notification bell/drawer for both buyer and seller accounts.

---

## 3. Cart Availability & Stock Errors (`POST /api/cart/items`, `PUT /api/cart/items/{id}`)

Both adding to cart (`POST /api/cart/items`) and updating quantity (`PUT /api/cart/items/{id}`) now validate that the product is `active` and that requested quantity (including existing cart quantity on add) does not exceed `stock_quantity` when `manage_stock` is `true`.

Guest cart transfer (`POST /api/cart/transfer`) also skips inactive products and caps merged quantities at available stock.

**Error response (`422`):**
```json
{
  "success": false,
  "status": "fail",
  "status_code": 422,
  "message": "Only 3 unit(s) of 'Modern Sofa' are available.",
  "data": {
    "available_stock": 3
  }
}
```
*(For inactive/unavailable items, `available_stock` is `0`.)*

**New fields on each item in `CartResource` / `CartItemResource`:**
```json
{
  "id": 12,
  "quantity": 2,
  "is_available": true,
  "stock_status": "low_stock",
  "max_quantity": 3
}
```
- `stock_status`: `"in_stock"` | `"low_stock"` (≤ 5) | `"out_of_stock"` | `"unavailable"`
- `max_quantity`: integer limit when `manage_stock` is `true`, or `null` when stock is unlimited

**Frontend steps:**
1. Handle `422` responses on add-to-cart and quantity-update calls by showing `error.data.message` and clamping quantity pickers to `error.data.data?.available_stock`.
2. In the cart UI, disable checkout or show warnings if any item has `is_available === false` or `stock_status === "unavailable"` / `"out_of_stock"`, and set the quantity stepper max to `item.max_quantity` (when non-null).

---

## 4. Shipping & Checkout (`GET /api/checkout/shipping-methods`, `POST /api/checkout/calculate`)

Shipping is now driven by the `shipping_rates` database table (with `config/checkout.php` fallback) and supports `free_above` free-shipping thresholds.

**`GET /api/checkout/shipping-methods` item shape:**
```json
{
  "id": "standard",
  "name": "Standard Delivery",
  "description": "Delivery in 3–5 business days",
  "price": 1500,
  "original_price": 1500,
  "is_free": false,
  "free_above": null,
  "delivery_estimate": "3–5 business days"
}
```

**Frontend steps:**
1. Fetch shipping options from `GET /api/checkout/shipping-methods` rather than hardcoding rates.
2. Call `POST /api/checkout/calculate` with `{ "shipping_method": selectedId }` whenever the cart or selected shipping method changes so effective prices (including `free_above` waivers) come from the server.
3. Submit `POST /api/checkout/place-order` with flat fields (`shipping_name`, `shipping_address`, `shipping_city`, `shipping_state`, `shipping_postal_code`, `shipping_country`, `shipping_phone`, `shipping_method`, `notes`) and redirect the user to `data.payment.authorization_url`.

---

## 5. Product List Rooms, Product Detail Variants & Variant Images

- **Product list (`GET /api/products`):** `ProductListResource` now includes `locations` (`[{ id, name }]`), `subcategory` (string name), `active_reviews_count`, `overall_rating`, and `sales_count`.
- **Filterable ranking & discount-aware price filters:** `GET /api/products` now supports `sort_by=top` and `sort_by=trending` combined with all existing filters (`category_id`, `subcategory_id`, `location_id[]`, `is_featured`, `min_price`/`max_price`, `attributes`). `min_price`/`max_price` now filter against active discounted prices.
- **Reviews (`ProductResource` & `GET /api/products/{id}/reviews`):** `verified_purchase` is now derived from delivered order history, `images` is always normalized as an array (`[]` when empty), and `ProductResource::latest_reviews` is eager-loaded with top-3 active parent reviews.
- **Product detail (`GET /api/products/{id}` & `GET /api/products/slug/{slug}`):** `ProductResource` now includes `variants[]`:
  ```json
  {
    "id": 4,
    "name": "Walnut / Large",
    "price": "185000.00",
    "manage_stock": true,
    "stock_quantity": 5,
    "is_in_stock": true,
    "images": [{ "id": 9, "url": "https://..." }],
    "attributes": [
      {
        "id": 1,
        "name": "Color",
        "value": { "id": 7, "name": "Walnut", "representation": { "hex": "#5C4033" } }
      }
    ]
  }
  ```
- **Public variant reads:** `GET /api/products/{productId}/variants` and `GET /api/products/variants/{id}` work publicly for `active` products.
- **Seller variant images:**
  - Upload: `POST /api/products/variants/{id}/images` (`multipart/form-data` with `images[]`)
  - Delete: `DELETE /api/products/variants/{id}/images/{imageId}`
- **Non-active product visibility:** `GET /api/products/{id}` and `/slug/{slug}` now return `404` for `draft`, `paused`, or `denied` products unless requested by the owning seller or an admin.

**Frontend steps:**
1. Render room chips on product cards using `product.locations` from `GET /api/products`.
2. On product detail pages, render variant selectors from `product.variants`, update displayed price/stock/gallery from the selected variant, and pass `variant_id` (instead of `product_id`) to `POST /api/cart/items`.
3. On the seller product/variant editor, wire variant image upload/delete to `/api/products/variants/{id}/images*`.

---

## 6. Product Publishing & Required Attributes (`POST /api/products/{product}/publish`)

Publishing now validates every `is_required: true` attribute defined on the product's subcategory schema (`subcategory_attributes` pivot).

**Error response (`422`):**
```json
{
  "success": false,
  "status": "fail",
  "status_code": 422,
  "message": "Product cannot be published: Missing required attributes: Color, Upholstery Material"
}
```

**Frontend steps:**
1. Fetch the schema via `GET /api/attributes/subcategory/{subcategoryId}` and enforce `is_required` fields in the seller creation wizard before calling publish.
2. Surface `422` publish errors directly on the review/publish step and link back to the attributes step.

---

## 7. Buyer Order Pagination (`GET /api/orders`)

`GET /api/orders` now returns a paginated object instead of a flat array, accepting `?per_page=` (`1..100`, default `15`) and `?page=`.

**Response shape:**
```json
{
  "success": true,
  "data": {
    "orders": [ ... ],
    "pagination": {
      "current_page": 1,
      "last_page": 3,
      "per_page": 15,
      "total": 42,
      "has_more_pages": true
    }
  }
}
```

**Frontend steps:**
1. Update the buyer orders list/dashboard store to read `response.data.orders` and `response.data.pagination` instead of treating `response.data` as an array.
2. Seller orders also work at `/api/seller/orders` (with optional `?status=` and `?per_page=` pagination; `/api/sellers/seller/orders` remains active for backward compatibility). Buyer `GET /api/orders` also supports `?status=`.

---

## 10. 2FA Login Challenge, Refunds & Seller Payouts

- **2FA Login Challenge:** When `POST /api/user/login` returns `requires_2fa: true`, read `data.challenge_token` and submit `POST /api/2fa/challenge` with `{ challenge_token, code }` (6-digit email code or single-use recovery code).
- **Paid Order Refunds:** Buyers can request a refund within 24 hours of payment via `POST /api/orders/{orderNumber}/refund` (`{ reason }`); admins review via `GET /api/admin/refunds/pending` and `POST /api/admin/refunds/{id}/approve|reject`.
- **Seller Earnings & Payouts:**
  - `GET /api/seller/earnings/summary` → `{ available, pending, processing_payouts, paid_out, total_gross, total_fees, total_net }`
  - `GET /api/seller/earnings` & `GET /api/seller/payouts` (paginated)
  - `POST /api/seller/payouts` (`{ amount? }` — requires bank details via `/api/seller/update-payment-info`, which now accepts `bank_code` or `bank_routing_number`)
  - Admin queue: `GET /api/admin/payouts/pending`, `POST /api/admin/payouts/{id}/process|complete|fail`

---

## 8. Seller KYC Review Flow & Progress

`POST /api/seller/verify-kyc` no longer auto-approves KYC on upload. It sets `kyc_status = "pending"` and clears `kyc_verified_at`. Files are stored privately and served only via `GET /api/sellers/{seller}/document` (owner or admin).

**Seller progress (`GET /api/seller/progress`):**
The `kyc_verification` item inside `data.optional_steps` now includes `status` and `rejection_reason`:
```json
{
  "id": "kyc_verification",
  "name": "KYC Verification",
  "completed": false,
  "status": "rejected",
  "rejection_reason": "ID image is blurry",
  "required": false
}
```
(`status` values: `"none"` | `"pending"` | `"approved"` | `"rejected"`)

- **Admin KYC endpoints (require `role:admin`):**
  - `GET /api/admin/kyc/pending?per_page=20` → `{ sellers, pagination }`
  - `POST /api/admin/kyc/{seller}/approve`
  - `POST /api/admin/kyc/{seller}/reject` with `{ "reason": "..." }`
  - `GET /api/sellers/{seller}/document?index=0|1` — downloads front/back KYC document when multiple files are uploaded (`id_documents[]` persisted).
- **Phone verification (`POST /api/seller/verify-phone`):** Now validates phone number format (`min:7`, `max:20`).
- **Business profile category (`POST /api/seller/update-profile`):** Accepts `business_category_id` (recommended, from `GET /api/categories`) or a matching category name/slug in `business_category`, syncing both `business_category_id` and `business_category` and returning `category: { id, name, slug }`. Unknown free-text categories now return `422`.

---

## 11. Signup, Product Validation & Unpaid Order Expiry

- **Signup email validation:** `POST /api/user/signup` now validates `email` format (`required|email|unique:users,email`).
- **Product creation & upload validation:**
  - `POST /api/products/basic-info` accepts only `status: "draft" | "active"` (rejects `"inactive"` on create).
  - Product create and update require `price > 0`.
  - Maximum **10 images per product** is enforced across creation, update (counting existing minus deleted), and `POST /api/products/{product}/images`.
- **Unpaid order expiry (`orders:expire-unpaid`):** Pending unpaid orders older than `CHECKOUT_UNPAID_ORDER_EXPIRY_MINUTES` (default `30` min) are automatically cancelled and restocked by the scheduler (`everyFiveMinutes`).
- **Stock alerts:** Sellers receive in-app/email notifications (`product_low_stock` at ≤ 5 units, `product_out_of_stock` at 0) when orders or inventory adjustments cross stock thresholds.

**Frontend steps:**
1. In the seller onboarding/KYC UI, display badges for `none`, `pending` ("Under Review"), `approved`, and `rejected` (showing `rejection_reason` and a resubmit form).
2. Never link KYC images to `/storage/seller-documents/...`; fetch/download through `GET /api/sellers/{seller}/document` with credentials.
3. Build the admin KYC review queue using `/api/admin/kyc/pending`, `/approve`, and `/reject`.

---

## 9. Catalogue & Taxonomy Endpoints

- Public reads (`GET`) remain open on `/api/categories`, `/api/locations`, `/api/subcategories`, `/api/attributes`, `/api/attributes/{id}/values`.
- All write verbs (`POST`, `PUT`, `PATCH`, `DELETE`) on those resources and `POST /api/attributes/subcategory/{id}/attach` require `auth:sanctum` + `role:admin`.
- Subcategory filter flags (`is_filterable`) are enabled for seeded attributes (`2026_12_04_000001_enable_filters_for_seeded_subcategory_attributes`).

---

## 12. Streamlined "Become a Seller" Onboarding, Bank Verification & Payout Gating

### Consolidated Onboarding (`POST /api/seller/onboard`)
Instead of calling `/update-profile`, `/accept-agreement`, and `/complete-onboarding` separately, the frontend can now submit business profile and agreement acceptance in a single request (`POST /api/seller/onboard`):

```json
{
  "business_name": "Kafinta Craft",
  "business_description": "Handcrafted dining & living furniture",
  "business_address": "12 Admiralty Way",
  "city": "Lekki",
  "state": "Lagos",
  "business_category_id": 1,
  "years_in_business": 4,
  "business_website": "https://kafintacraft.ng",
  "phone_number": "+2348012345678",
  "agreement_accepted": true,
  "agreement_version": "1.0"
}
```
- `city`, `state`, `years_in_business`, and optional `phone_number` are also supported on `POST /api/seller/update-profile`.
- **Category validation:** `business_category_id` (canonical ID from `GET /api/categories`) or a matching category name/slug in `business_category` is required; arbitrary category text returns `422`.
- **Auto-completion:** If email and phone are already verified, `POST /api/seller/onboard` automatically assigns the `seller` role and sets `onboarding_completed: true`. Otherwise it still saves the profile & agreement (`200`) and returns `onboarding_completed: false` with `missing_required_steps` so user input is never lost.

### Field-Keyed Validation Errors
All validation failures across `/api/seller/*` (`onboard`, `verify-phone`, `update-profile`, `verify-kyc`, `accept-agreement`, `resolve-bank`, `update-payment-info`, `update-social-media`, `admin/kyc/*/reject`) now use Laravel's structured `errors` format (`respondWithValidationError`):
```json
{
  "success": false,
  "status": "fail",
  "status_code": 422,
  "message": "Validation failed",
  "errors": {
    "business_name": ["The business name field is required."]
  }
}
```

### Paystack Bank Lookup & NGN-Only Payout Setup
PayPal has been removed from `/api/seller/update-payment-info` (returns `422` if `payment_method` is not `bank_transfer`; `payment_method` now defaults to `bank_transfer` when omitted).

New endpoints (require `auth:sanctum`):
- `GET /api/seller/banks?country=nigeria` → returns `{ banks: [{ name, code, slug, type }] }` from Paystack (cached 12h).
- `POST /api/seller/resolve-bank` with `{ "account_number": "0123456789", "bank_code": "058" }` → verifies the NUBAN account via Paystack and returns `{ account_number, account_name, bank_id }`.
- `POST /api/seller/update-payment-info` with `{ bank_name, bank_code, bank_account_number, bank_account_name?, verify_with_paystack? }`:
  - If `bank_account_name` is omitted (or `verify_with_paystack: true`), the backend resolves and stores the verified account name from Paystack automatically.

### `is_verified`, Phone OTP & Payout Gating (Option C)
- Completing onboarding (`email_verified` + Business Profile + Seller Agreement) grants the `seller` role so the user can create and manage products without being blocked by SMS OTP.
- **Phone OTP verification:**
  - `POST /api/seller/send-phone-otp` (`{ phone_number? }`, throttled `3 req / 5 min`) sends a 6-digit OTP via `SMS_DRIVER` (`log` in local/staging — written to `storage/logs/laravel.log`; `termii` in production) and returns `{ phone_number, expires_at, driver }`.
  - `POST /api/seller/verify-phone` (`{ phone_number, verification_code }`, throttled `10 req / 5 min`) verifies the 6-digit code (max 5 failed attempts). Updating `phone_number` later resets `phone_verified_at` until the new number is verified.
- **High-risk action gates:**
  - `POST /api/seller/update-payment-info` requires `phone_verified_at` (`422` otherwise).
  - `POST /api/seller/payouts` requires **both** `phone_verified_at` and KYC approval (`kyc_status === "approved"`), returning `422` otherwise.
- `is_verified` stays `false` until an admin approves KYC (`POST /api/admin/kyc/{seller}/approve`).
- `GET /api/seller/progress` includes top-level `onboarding_completed`, `is_verified`, `phone_verified`, `kyc_approved`, and `payout_eligible` booleans (with `phone_verification` under `optional_steps`).

**Frontend steps:**
1. Populate the category `<select>` from `GET /api/categories` and submit `business_category_id` alongside `city`, `state`, `years_in_business`, and `agreement_accepted` to `POST /api/seller/onboard`.
2. Render field-level form errors from `error.data.errors` instead of reading only `error.data.message`.
3. Add a two-step Phone OTP flow (`POST /api/seller/send-phone-otp` → `POST /api/seller/verify-phone`) in Seller Settings / before Payout Bank Setup.
4. Replace free-text bank inputs with `GET /api/seller/banks` + live `POST /api/seller/resolve-bank` lookup when 10 digits are entered, and remove PayPal UI options.
5. Show phone OTP / KYC verification prompts on the seller payouts/withdrawals screen whenever `payout_eligible === false`.
