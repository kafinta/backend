# Nuxt order and Paystack integration

## Local URLs

```env
NUXT_PUBLIC_API_BASE=http://localhost:8000/api
```

The Nuxt app may stay on `http://localhost:3000`. Laravel CORS already covers the API paths. Paystack webhooks cannot reach localhost, so the Laravel backend must be exposed with ngrok or Cloudflare Tunnel.

Update the backend `.env` whenever the tunnel URL changes:

```env
FRONTEND_URL=http://localhost:3000
PAYSTACK_CALLBACK_URL="https://YOUR-TUNNEL/api/payments/paystack/callback"
```

Paystack redirects to `FRONTEND_URL` by default. Set `PAYSTACK_FRONTEND_URL`
only if its redirect destination should differ from the app's frontend URL.

Configure this Paystack webhook URL:

```text
https://YOUR-TUNNEL/api/payments/paystack/webhook
```

After changing `.env`:

```bash
php artisan optimize:clear
```

## Authentication

Protected endpoints require the same authentication method already used by the app:

```http
Authorization: Bearer YOUR_SANCTUM_TOKEN
Accept: application/json
Content-Type: application/json
```

For cookie/session authentication, send requests with credentials enabled. Do not expose `PAYSTACK_SECRET_KEY` in Nuxt. The public key is available as `PAYSTACK_PUBLIC_KEY` only if the frontend later uses Paystack Inline; the current backend flow uses the returned authorization URL.

## Checkout flow

### 1. Review cart

```http
GET /api/cart/
```

For guest cart support, preserve the `cart_session_id` cookie or send the cart session in `X-Cart-Session`.

### 2. Calculate totals

```http
POST /api/checkout/calculate
```

The request body is optional; the endpoint calculates the current cart totals. The server is authoritative for prices, discounts, stock, and the final total. Do not calculate the payment amount from frontend state.

For shipping, rates come from the `shipping_rates` table (`GET /api/checkout/shipping-methods`), supporting `free_above` thresholds, with `config/checkout.php` fallback:

- `standard`: NGN 1,500, default
- `express`: NGN 3,500
- `free`: NGN 0

Pass the selected method when calculating totals:

```json
{ "shipping_method": "standard" }
```

### 3. Create order and initialize Paystack

```http
POST /api/checkout/place-order
```

Request:

```json
{
  "shipping_name": "Test Customer",
  "shipping_address": "1 Test Street",
  "shipping_city": "Lagos",
  "shipping_state": "Lagos",
  "shipping_postal_code": "100001",
  "shipping_country": "Nigeria",
  "shipping_phone": "+2348000000000",
  "shipping_method": "standard",
  "notes": "Leave at reception"
}
```

Successful response shape:

```json
{
  "success": true,
  "data": {
    "id": "ORD7B2M9X4Q8ZP1C",
    "order_number": "ORD7B2M9X4Q8ZP1C",
    "status": "pending",
    "currency": "NGN",
    "shipping_method": "standard",
    "subtotal": "5000.00",
    "shipping_cost": "1500.00",
    "total": "6500.00",
    "payment": {
      "provider": "paystack",
      "reference": "KAF-ORD7B2M9X4Q8ZP1C-AB12CD34",
      "authorization_url": "https://checkout.paystack.com/...",
      "amount": 650000,
      "currency": "NGN",
      "status": "pending",
      "paid_at": null
    },
    "items": []
  }
}
```

`payment.amount` is in kobo. `650000` means `NGN 6,500.00`.

Redirect the browser to `payment.authorization_url`:

```ts
window.location.assign(response.data.payment.authorization_url)
```

The backend callback verifies the Paystack reference, then redirects the browser to the Nuxt payment result route:

```text
http://localhost:3000/{username}/buying/payment?status=success&reference=KAF-ORD...&order={order_number}
```

The frontend route should still call `GET /api/payments/verify?reference=...` and treat that response as authoritative. It must not infer payment success from the redirect query alone. Failed callbacks redirect with `status=failed`.

### 4. Payment completion

Paystack redirects to the configured backend callback. The backend verifies the reference with Paystack before setting `orders.paid_at`. The webhook also verifies successful charges and is the source of truth for asynchronous completion.

For a customer-facing result page, the Nuxt app can show a pending/payment-verifying state and then call:

```http
GET /api/payments/verify?reference=KAF-ORD...
```

The reference must belong to the authenticated user. A successful payment returns `payment.status: "success"` and `paid_at`; failed or abandoned payments remain unpaid.

### 5. Refresh order state

```http
GET /api/orders/{order_number}
GET /api/orders
```

The order response includes:

```json
{
  "status": "pending",
  "paid_at": null,
  "is_paid": false,
  "payment": {
    "reference": "KAF-...",
    "status": "success",
    "paid_at": "2026-09-27T12:00:00.000000Z"
  }
}
```

Treat `order.paid_at` or `order.is_paid` as the paid-order signal. Do not mark an order paid from a frontend callback alone.

## Order actions

```http
POST /api/orders/{order_number}/cancel
POST /api/orders/{order_number}/refund
```

Only pending unpaid orders can be cancelled directly (restoring reserved stock). Abandoned pending unpaid orders are also automatically cancelled and restocked after `CHECKOUT_UNPAID_ORDER_EXPIRY_MINUTES` (default `30` minutes) via the scheduled `orders:expire-unpaid` command. For paid orders within the refund window (`CHECKOUT_REFUND_WINDOW_HOURS`, default 24h), buyers can submit `POST /api/orders/{order_number}/refund` with `{ "reason": "..." }`, and admins approve/reject via `/api/admin/refunds/{id}/approve|reject`.

Customer order statuses are normally:

```text
pending -> processing -> shipped -> delivered
pending -> cancelled
processing -> cancelled
```

Seller fulfillment:

```http
GET /api/seller/orders
GET /api/seller/orders/{id}
PUT /api/seller/orders/{id}/status
```
*(Legacy `/api/sellers/seller/orders*` routes also remain active.)*

Request:

```json
{ "status": "processing" }
```

Seller processing is rejected until the order is paid. Terminal statuses cannot be moved backwards.
Seller order responses contain only the seller's own order items and fulfillment-relevant customer/shipping details. Payment gateway credentials and authorization URLs are not exposed.
Seller order endpoints are restricted to users with the `seller` role; administrators do not use these endpoints.
Marking items as `delivered` automatically records seller earnings for payout.

## Local test checklist

1. Start MySQL and run `php artisan migrate`.
2. Put Paystack `pk_test_...` and `sk_test_...` values in the backend `.env`.
3. Start Laravel with `php artisan serve`.
4. Start the queue worker:
   `php artisan queue:work --queue=high,default --sleep=3 --tries=3 --timeout=120`.
5. Start Nuxt on port 3000.
6. Start a tunnel for Laravel: `ngrok http 8000`.
7. Update `PAYSTACK_CALLBACK_URL` and the Paystack webhook URL with the current HTTPS tunnel URL.
8. Add a product to the cart and place an order.
9. Redirect to Paystack's authorization URL and use a Paystack test card.
10. Confirm `GET /api/payments/verify` and `GET /api/orders/{order_number}` show the payment as successful.
11. Confirm seller status updates work only after payment verification.

## Backend requirements for the frontend order flow

The frontend now expects these authenticated endpoints and response fields:

- `POST /api/checkout/calculate` reads the current cart and returns a server-side calculation; its request body is optional.
- `POST /api/checkout/place-order` returns `data.id`, `data.payment.reference`, and `data.payment.authorization_url`.
- `GET /api/orders` returns `{ "orders": [], "pagination": { current_page, last_page, per_page, total, has_more_pages } }` (accepts `?per_page=` and `?status=`).
- `GET /api/orders/{order_number}` returns the order with `items`, `total`, payment state, and status. The order number is `ORD` followed by 14 uppercase letters/numbers.
- `GET /api/payments/verify?reference=...` is scoped to the authenticated user and returns payment/order state.
- `POST /api/orders/{order_number}/cancel` enforces cancellation rules and restores reserved stock; `POST /api/orders/{order_number}/refund` submits a paid-order refund request.
- `GET /api/seller/orders` (or `/api/sellers/seller/orders`) returns seller-visible orders (supports optional `?status=` and `?per_page=`).
- `PUT /api/seller/orders/{id}/status` validates paid-order and status-transition rules and records seller earnings when `delivered`.

The frontend must call the authenticated verify endpoint from its payment result page after the callback redirect. CORS/session credentials, CSRF handling, authorization policies, stock reservation/release, webhook processing, and idempotency for repeated place-order requests are backend responsibilities.

Never commit `.env`, the Paystack secret key, or real card details.
