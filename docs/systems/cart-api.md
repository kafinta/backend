# Cart System API Documentation

## Overview
The Cart API allows both guests and authenticated users to manage their shopping cart. It supports session-based carts for guests (using an HTTP-only `cart_session_id` cookie or `X-Cart-Session` header) and user-based carts for authenticated users. After login, a guest cart can be merged into the user's cart. Checkout is handled via `/api/checkout/*`.

---

## Route Structure

| Method | Endpoint | Purpose | Auth |
|---|---|---|---|
| `GET` | `/api/cart` | View cart | Optional |
| `POST` | `/api/cart/items` | Add product or variant | Optional |
| `PUT` | `/api/cart/items/{id}` | Update item quantity | Optional |
| `DELETE` | `/api/cart/items/{id}` | Remove item | Optional |
| `DELETE` | `/api/cart` | Clear cart | Optional |
| `POST` | `/api/cart/transfer` | Transfer guest cart | Required |

---

## Endpoints

### 1. View Cart
**`GET /api/cart`**

**Response (`200`):**
```json
{
  "success": true,
  "status": "success",
  "status_code": 200,
  "message": "Cart retrieved successfully",
  "data": {
    "id": 1,
    "user_id": null,
    "session_id": "abc123...",
    "expires_at": "2026-01-07T10:30:00Z",
    "is_expired": false,
    "items": [
      {
        "id": 1,
        "cart_id": 1,
        "product_id": 5,
        "variant_id": null,
        "quantity": 2,
        "price": 8000,
        "original_price": 10000,
        "discounted_price": 8000,
        "discount_amount": 2000,
        "subtotal": 16000,
        "is_available": true,
        "stock_status": "in_stock",
        "max_quantity": 10,
        "product": { },
        "variant": null
      }
    ],
    "totals": {
      "total_price": 16000,
      "item_count": 1,
      "total_quantity": 2
    },
    "total_price": 16000,
    "item_count": 1,
    "total_quantity": 2
  }
}
```

---

### 2. Add Item to Cart
**`POST /api/cart/items`**

**Request Body (`product_id` OR `variant_id`):**
```json
{
  "product_id": 5,
  "quantity": 2
}
```

**Response (`200`):** Returns a `CartItemResource` (`data` is the created/updated item with `is_available`, `stock_status`, and `max_quantity`).

**Validation & Availability Errors (`422`):**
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
*(Returns `available_stock: 0` when the product is `draft`, `paused`, `denied`, or out of stock.)*

---

### 3. Update Cart Item
**`PUT /api/cart/items/{id}`**

**Request Body:**
```json
{
  "quantity": 5
}
```

Validates `product.status === 'active'` and available stock, returning `200` with updated `CartItemResource` or `422` with `data.available_stock` / `404` if not found.

---

### 4. Remove Cart Item
**`DELETE /api/cart/items/{id}`**

Returns `200` with updated `CartResource`.

---

### 5. Clear Cart
**`DELETE /api/cart`**

Returns `200` with emptied `CartResource`.

---

### 6. Transfer Guest Cart After Login
**`POST /api/cart/transfer`** *(or `GET /api/cart/transfer-after-login`)*

**Authentication:** Required

Merges guest cart items into the authenticated user's cart, skipping inactive products and capping merged quantities at available stock. Returns `200` with `CartResource` (or `200` `"No guest cart found"` when no guest cart exists).
