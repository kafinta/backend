# Backend Backlog — Progress Tracker

Items ordered fastest-to-implement first. Each item shows what was broken, what the fix is,
and its current status.

---

## 1. Notification route shape ✅ Done

**What was wrong:**  
Notification routes were nested inside `Route::prefix('sellers')`, making them live at
`/api/sellers/notifications`. Notifications are user-scoped — buyers get order confirmations
too. The wrong prefix also meant the `auth:sanctum` guard applied but no role gate, which
was accidental rather than intentional.

**Fix:**  
Move routes out of the sellers prefix to `/api/notifications`. No controller changes needed.

**Endpoints (new):**
```
GET    /api/notifications
GET    /api/notifications/unread-count
POST   /api/notifications/{id}/read
POST   /api/notifications/mark-all-read
DELETE /api/notifications/{id}
GET    /api/notifications/preferences
PUT    /api/notifications/preferences
```

---

## 2. Order pagination ✅ Done

**What was wrong:**  
`OrderService::getUserOrders()` called `->get()`, returning every order in one shot.
`OrderController::index()` accepted no query parameters.

**Fix:**  
Accept `per_page` (default 15, max 100) in `GET /api/orders`. Service returns a paginator.
Response includes a `pagination` block.

**Response shape:**
```json
{
  "data": {
    "orders": [...],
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

---

## 3. Publish-time required attributes ✅ Done

**What was wrong:**  
`reviewAndPublish` only checked whether *any* attributes were set (`attributeValues()->exists()`).
It did not enforce `is_required: true` attributes on the subcategory's schema.

**Fix:**  
Before setting status to `active`, call `ProductAttributeService::validateRequiredAttributes()`
which throws if any `is_required` pivot attribute is missing from the product's attribute values.
Return a 422 listing the missing attribute names.

---

## 4. Cart availability check ✅ Done

**What was wrong:**  
`CartService::addProductToCart()` and `addVariantToCart()` performed no stock check.
Overselling was only caught at checkout lock, meaning a user could fill a cart with
out-of-stock items and not discover the problem until payment.

**Fix:**  
Before inserting or incrementing a cart item, check:
- Product status is `active`
- If `manage_stock` is true, available stock ≥ requested quantity (accounting for
  what is already in the cart)

Returns a structured 422 with `available_stock` so the frontend can show the right message.

**Error response:**
```json
{
  "success": false,
  "message": "Only 3 units of 'Modern Sofa' are available",
  "data": { "available_stock": 3 }
}
```

---

## 5. KYC review flow ✅ Done

**What was wrong:**  
Sellers could upload KYC documents, but `kyc_verified_at` was set immediately on upload
with no admin review step. Admin had no endpoints to list pending submissions,
approve, or reject.

**Fix:**  
- Add `kyc_status` column (`pending` | `approved` | `rejected`) and `kyc_rejection_reason`
  to the sellers table.
- On KYC upload: set `kyc_status = pending`, clear `kyc_verified_at`.
- Admin endpoints:
  - `GET  /api/admin/kyc/pending` — list sellers awaiting review
  - `POST /api/admin/kyc/{seller}/approve` — set approved + timestamp
  - `POST /api/admin/kyc/{seller}/reject` — set rejected + reason
- Seller progress endpoint reflects `kyc_status` rather than presence of `kyc_verified_at`.

---

## 6. Refunds ✅ Done

**What was wrong:**  
`OrderService::cancelOrder()` threw `'Paid orders cannot be cancelled until refunds are supported'`
for any paid order. No refund model, no Paystack refund call, no admin tooling.

**Fix (MVP scope):**  
- `refunds` table: `order_id`, `amount`, `reason`, `status` (`pending`|`processed`|`failed`),
  `paystack_refund_id`, timestamps.
- `Refund` model + `RefundService` that calls Paystack's refund API.
- Buyer can request a refund on a paid order within a cancellation window (configurable,
  default 24 h) — `POST /api/orders/{orderNumber}/refund`.
- Admin approves/rejects — `POST /api/admin/refunds/{id}/approve`,
  `POST /api/admin/refunds/{id}/reject`.
- On approval, `RefundService` calls Paystack, writes `paystack_refund_id`, sets `processed`.

---

## 7. Payouts / earnings ✅ Done

**What was wrong:**  
No implementation existed. Sellers had no way to see earnings or request withdrawals.

**Fix:**  
- `seller_earnings` table: `seller_id`, `order_item_id`, `gross_amount`, `platform_fee`,
  `net_amount`, `status` (`pending`|`available`|`paid_out`), `available_at`, timestamps.
- Earnings created when an order item moves to `delivered` status.
- `payouts` table: `seller_id`, `amount`, `bank_code`, `account_number`,
  `status` (`pending`|`processing`|`completed`|`failed`), `reference`, timestamps.
- Seller endpoints:
  - `GET  /api/seller/earnings` — paginated earnings history
  - `GET  /api/seller/earnings/summary` — total available, pending, paid out
  - `POST /api/seller/payouts` — request a payout (requires bank details on seller profile)
  - `GET  /api/seller/payouts` — payout history
- Admin endpoints:
  - `GET  /api/admin/payouts/pending` — queue of pending payouts
  - `POST /api/admin/payouts/{id}/process` — mark processing + initiate transfer
  - `POST /api/admin/payouts/{id}/complete` — mark completed
  - `POST /api/admin/payouts/{id}/fail` — mark failed + reason

---

## Status Summary

| # | Item | Status | Notes |
|---|---|---|---|
| 1 | Notification route shape | ✅ Done | Moved from `/sellers/notifications` to `/notifications` |
| 2 | Order pagination | ✅ Done | `GET /orders?per_page=15`, max 100, returns pagination block |
| 3 | Publish-time required attributes | ✅ Done | `reviewAndPublish` now validates `is_required` pivot attributes |
| 4 | Cart availability check | ✅ Done | Stock + status checked on add-to-cart; 422 with `available_stock` |
| 5 | KYC review flow | ✅ Done | `kyc_status` column, pending on submit, admin approve/reject endpoints, `Seller::$fillable` + `getProgress()` fixed |
| 6 | Refunds | ✅ Done | `refunds` table, Paystack refund integration, `POST /orders/{orderNumber}/refund`, admin approve/reject |
| 7 | Payouts / earnings | ✅ Done | `seller_earnings` & `payouts` tables, earnings on `delivered`, seller & admin payout endpoints |

---

*See [BACKEND-CONTRACT-STATUS.md](BACKEND-CONTRACT-STATUS.md) for the full frontend contract & backend audit tracker.*
