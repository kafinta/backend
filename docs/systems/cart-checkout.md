# Cart & Checkout System

Handles guest/authenticated shopping carts, stock/status availability checks, guest-to-user cart merging, DB-backed shipping rates with free thresholds, totals calculation, and order placement.

**Source files:** [CartController.php](../../app/Http/Controllers/CartController.php), [CartService.php](../../app/Services/CartService.php), [CheckoutController.php](../../app/Http/Controllers/CheckoutController.php), [CartResource.php](../../app/Http/Resources/CartResource.php), [CartItemResource.php](../../app/Http/Resources/CartItemResource.php), [CheckoutResource.php](../../app/Http/Resources/CheckoutResource.php)

---

## Endpoints

### Cart (`routes/api.php`)
Guest carts resolve `session_id` from `X-Cart-Session` header, `session_id` param, or `cart_session_id` HTTP-only cookie.

| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `/api/cart` | Public / Session | View cart items, totals, and availability metadata |
| `POST` | `/api/cart/items` | Public / Session | Add `{ product_id?, variant_id?, quantity }` (`200` on success, `422` if inactive/over-stock) |
| `PUT` | `/api/cart/items/{id}` | Public / Session | Update `{ quantity }` (`422` if inactive/over-stock) |
| `DELETE` | `/api/cart/items/{id}` | Public / Session | Remove item |
| `DELETE` | `/api/cart` | Public / Session | Clear cart |
| `POST` | `/api/cart/transfer` | `auth:sanctum,web` | Merge guest cart into authenticated user cart (skips inactive, caps to stock) |
| `GET` | `/api/cart/transfer-after-login` | `auth:sanctum,web` | GET alias for post-login cart transfer |

### Checkout
| Method | Path | Auth / Throttle | Purpose |
|---|---|---|---|
| `GET` | `/api/checkout/shipping-methods` | Public | List active `shipping_rates` options (`standard`, `express`, `free`) |
| `GET` | `/api/checkout/payment-methods` | Public | List configured payment methods (`paystack`) |
| `POST` | `/api/checkout/calculate` | Public (`30/min`) | Calculate subtotal, shipping (with `free_above`), total, and methods |
| `POST` | `/api/checkout/place-order` | `auth:sanctum,web` (`10/min`) | Reserve stock, create `pending` order, initialize Paystack, clear cart |

---

## Key Request & Response Contracts

### Cart Availability Metadata & `422` Stock Errors
Each item in `CartResource.items[]` (`CartItemResource`) emits:
```json
{
  "id": 12,
  "product_id": 5,
  "variant_id": null,
  "quantity": 2,
  "price": 15000,
  "original_price": 18000,
  "discounted_price": 15000,
  "discount_amount": 3000,
  "subtotal": 30000,
  "is_available": true,
  "stock_status": "low_stock",
  "max_quantity": 3
}
```
- `stock_status`: `"in_stock"` | `"low_stock"` (≤ 5) | `"out_of_stock"` | `"unavailable"`
- `max_quantity`: integer stock cap when `manage_stock` is `true`, or `null` when stock is unlimited.
- Adding or updating beyond available stock or for a non-active product returns `422` with `data.available_stock` (`0` for non-active items).

### Checkout Place Order (`POST /api/checkout/place-order`)
**Request (flat shipping fields):**
```json
{
  "shipping_name": "Ada Obi",
  "shipping_address": "14 Bourdillon Road",
  "shipping_city": "Lagos",
  "shipping_state": "Lagos",
  "shipping_postal_code": "101233",
  "shipping_country": "Nigeria",
  "shipping_phone": "+2348012345678",
  "shipping_method": "standard",
  "notes": "Call at gate"
}
```
- Returns `201` with `OrderResource` including `payment.authorization_url`, `payment.reference`, and `payment.amount_minor`.
- Self-ordering a seller's own product is blocked (`422`).
- If Paystack initialization throws after order creation, the backend rolls back by cancelling the unpaid order and restoring stock.

---

## Frontend Integration Notes
1. Always compute displayed shipping and order totals via `POST /api/checkout/calculate` (`{ shipping_method }`) rather than hardcoding rates.
2. Disable checkout when any cart item has `is_available === false` or `stock_status` is `"out_of_stock"` / `"unavailable"`.
3. Immediately after `POST /api/checkout/place-order`, redirect the customer to `data.payment.authorization_url`.
