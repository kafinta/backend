# Orders, Payments & Refunds System

Handles buyer order listing/cancellation, Paystack payment verification/callback/webhook, automatic unpaid order expiry, seller fulfillment, and 24-hour buyer refund requests with admin review.

**Source files:** [OrderController.php](../../app/Http/Controllers/OrderController.php), [SellerOrderController.php](../../app/Http/Controllers/SellerOrderController.php), [PaymentController.php](../../app/Http/Controllers/PaymentController.php), [RefundController.php](../../app/Http/Controllers/RefundController.php), [OrderService.php](../../app/Services/OrderService.php), [PaystackPaymentService.php](../../app/Services/PaystackPaymentService.php), [RefundService.php](../../app/Services/RefundService.php), [ExpireUnpaidOrders.php](../../app/Console/Commands/ExpireUnpaidOrders.php)

---

## Order Identifiers & Lifecycle
- Public/API order lookup uses `order_number` matching regex `ORD[A-Z0-9]{14}` (returned as both `id` and `order_number` on `OrderResource` and `SellerOrderResource`).
- Seller status updates (`PUT /api/seller/orders/{id}/status`) accept either numeric DB `orders.id` or `order_number` depending on `SellerOrderService`, and require the order to be paid before advancing fulfillment.
- Delivering an item (`status: "delivered"`) automatically records a `SellerEarning` row (with configurable `CHECKOUT_PLATFORM_FEE_RATE`, default `10%`).
- **Unpaid order expiry (`orders:expire-unpaid`):** Scheduled `everyFiveMinutes` in `app/Console/Kernel.php`, cancels `pending` orders where `paid_at` is null and `created_at` is older than `CHECKOUT_UNPAID_ORDER_EXPIRY_MINUTES` (default `30` min), restoring reserved product/variant stock.

---

## Endpoints

### Buyer Orders (`auth:sanctum,web`)
| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/orders` | Paginated buyer orders (`?per_page=1..100` default `15`, `?page=`, `?status=pending\|processing\|shipped\|delivered\|cancelled`) |
| `GET` | `/api/orders/{orderNumber}` | Order detail (`ORD[A-Z0-9]{14}`) |
| `POST` | `/api/orders/{orderNumber}/cancel` | Cancel unpaid `pending` order & restore stock (`10/min`) |
| `POST` | `/api/orders/{orderNumber}/refund` | Request refund for paid order within `CHECKOUT_REFUND_WINDOW_HOURS` (default `24h`) (`5/min`, `{ reason }`) |

### Paystack Payments
| Method | Path | Auth | Purpose |
|---|---|---|---|
| `POST` | `/api/payments/orders/{orderNumber}/initialize` | `auth:sanctum,web` (`10/min`) | Re-initialize Paystack payment for unpaid order |
| `GET` | `/api/payments/verify` | `auth:sanctum,web` (`20/min`) | Verify `?reference=KAF-ORD...` (`KAF-ORD[A-Z0-9]{14}-[A-Z0-9]{8}`) for current buyer |
| `GET` | `/api/payments/paystack/callback` | Public | Paystack browser callback; verifies and redirects to `{PAYSTACK_FRONTEND_URL}/{username}/buying/payment?status=...&reference=...&order=...` |
| `POST` | `/api/payments/paystack/webhook` | Public (HMAC SHA-512) | Paystack `charge.success` webhook verified via `x-paystack-signature` |

### Seller Orders (`auth:sanctum,web`, `role:seller`)
*(Served cleanly at `/api/seller/orders/*`; legacy `/api/sellers/seller/orders/*` remains active for compatibility.)*

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/seller/orders` | List orders containing seller's items (`?status=`; pass `?per_page=` for paginated `{ orders, pagination }` shape) |
| `GET` | `/api/seller/orders/{id}` | View seller's portion of order |
| `PUT` | `/api/seller/orders/{id}/status` | Update status (`processing`, `shipped`, `delivered`) |

### Admin Refunds (`auth:sanctum`, `role:admin`)
| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/admin/refunds/pending` | Paginated pending refund queue (`?per_page=`) |
| `POST` | `/api/admin/refunds/{refund}/approve` | Approve refund, call Paystack `/refund`, cancel order & restore stock (`{ note? }`) |
| `POST` | `/api/admin/refunds/{refund}/reject` | Reject refund request (`{ reason }`) |

---

## Frontend Integration Notes
1. `GET /api/orders` returns `{ orders: [...], pagination: { current_page, last_page, per_page, total, has_more_pages } }`.
2. On `{username}/buying/payment`, always verify the transaction via `GET /api/payments/verify?reference=...` rather than trusting query parameters alone.
3. For seller order tables, pass `?per_page=15` to `/api/seller/orders` to use the consistent `{ orders, pagination }` response envelope.
