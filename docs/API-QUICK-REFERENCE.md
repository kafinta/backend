# API Quick Reference

## 🔧 Base Setup
```javascript
const API_BASE_URL = 'http://localhost:8000/api'

// Always include credentials for cookie auth
const fetchOptions = {
  credentials: 'include',
  headers: {
    'Content-Type': 'application/json',
    'Accept': 'application/json',
    'X-Requested-With': 'XMLHttpRequest'
  }
}
```

## 🔐 Authentication

### Register
```javascript
POST /api/user/signup
{
  "username": "johndoe",
  "email": "john@example.com",
  "password": "Password1!", // min 8 chars, upper, lower, number, special char
  "phone_number": "+2348000000000" // optional
}
```

### Login
```javascript
POST /api/user/login
{
  "email": "john@example.com",
  "password": "Password1!",
  "remember_me": true // optional
}

// If requires_2fa === true, complete login with:
POST /api/2fa/challenge
{
  "challenge_token": "challenge_token_from_login",
  "code": "123456" // 6-digit email code or 10-char recovery code
}
```

### Logout
```javascript
POST /api/user/logout
```

### Email Verification
```javascript
// With token (from email link)
POST /api/verify-email/token
{ "token": "verification_token" }

// With 6-digit code
POST /api/verify-email/code
{ "code": "123456" }

// Resend verification (authenticated)
POST /api/user/resend-verification-email
```

### Password Reset
```javascript
// Request reset
POST /api/forgot-password
{ "email": "john@example.com" }

// Reset with token
POST /api/reset-password/token
{
  "token": "reset_token",
  "password": "NewPassword1!",
  "password_confirmation": "NewPassword1!"
}

// Reset with 6-digit code
POST /api/reset-password/code
{
  "code": "123456",
  "password": "NewPassword1!",
  "password_confirmation": "NewPassword1!"
}
```

## 👤 User Profile

### Get Profile
```javascript
GET /api/user/profile
```

### Update Profile
```javascript
PUT /api/user/profile
{
  "username": "johndoe_updated",
  "phone_number": "+2348000000000"
}
```

### Upload Profile Picture
```javascript
POST /api/user/profile/upload-picture
// FormData with 'profile_picture' file
```

## 🛍️ Products & Variants

### Get Products (with filtering)
```javascript
GET /api/products?category_id=1&subcategory_id=1&location_id[]=1&search=chair&min_price=50&max_price=500&per_page=20&page=1

// Available filters:
// - category_id: Filter by category
// - subcategory_id: Single ID or array (subcategory_id[])
// - location_id: Room ID or array (location_id[])
// - search / keyword: Search product name
// - min_price, max_price: Price range
// - is_featured: boolean
// - seller_id: Seller user ID
// - stock_status: in_stock | out_of_stock
// - attributes: attributes[attrId][]=valId or attributes[attrId][min]=&attributes[attrId][max]=
// - sort_by: name | price | created_at | updated_at | relevance
// - sort_direction: asc | desc
// - per_page: Items per page (default: 15, max: 100)
// - page: Page number
```

### Ranked Home Products
```javascript
GET /api/products/top
GET /api/products/trending
GET /api/products/featured
```

### Create Product Basic Information
```javascript
POST /api/products/basic-info
// price must be greater than zero
// Optional status: draft | active (defaults to draft)
// Maximum 10 images per product across creation, update, and upload
```

### Get Single Product & Variants
```javascript
GET /api/products/{id}
GET /api/products/slug/{slug}
GET /api/products/{id}/attributes
GET /api/products/{id}/variants
GET /api/products/variants/{variantId}
```

## 📂 Categories, Rooms & Subcategories

```javascript
GET /api/categories
GET /api/categories?per_page=20&page=1
GET /api/categories/{id}/products
GET /api/locations
GET /api/locations?per_page=20&page=1
GET /api/locations/{id}/categories
GET /api/locations/{id}/products
GET /api/subcategories?category_id=1
```

Category and location indexes remain unpaginated unless `per_page` or `page` is supplied.
When paginated, `data` contains the resource list (`categories` or `locations`) and a
`pagination` object. `per_page` defaults to 15 and accepts 1–100; `page` must be at least 1.

## 🛒 Shopping Cart

```javascript
// View Cart (guest or authenticated)
GET /api/cart

// Add to Cart (product_id OR variant_id)
POST /api/cart/items
{
  "product_id": 1,
  "quantity": 1
}

// Update Cart Item
PUT /api/cart/items/{item_id}
{ "quantity": 3 }

// Remove from Cart
DELETE /api/cart/items/{item_id}

// Clear Cart
DELETE /api/cart

// Merge guest cart after login (authenticated)
POST /api/cart/transfer
```

## 📦 Checkout, Orders & Refunds

```javascript
// Shipping & Payment methods
GET /api/checkout/shipping-methods
GET /api/checkout/payment-methods

// Calculate Totals
POST /api/checkout/calculate
{ "shipping_method": "standard" }

// Place Order & Initialize Paystack (authenticated)
POST /api/checkout/place-order
{
  "shipping_name": "Jane Doe",
  "shipping_address": "123 Main St",
  "shipping_city": "Lagos",
  "shipping_state": "Lagos",
  "shipping_postal_code": "100001",
  "shipping_country": "Nigeria",
  "shipping_phone": "+2348000000000",
  "shipping_method": "standard",
  "notes": "Leave at gate"
}

// Verify Payment
GET /api/payments/verify?reference=KAF-ORD...

// Buyer Orders (paginated)
GET /api/orders?per_page=15&status=pending
GET /api/orders/{orderNumber}
POST /api/orders/{orderNumber}/cancel
POST /api/orders/{orderNumber}/refund
{ "reason": "Wrong item ordered" }
```

## 🔔 Notifications (Authenticated)

```javascript
GET    /api/notifications
GET    /api/notifications/unread-count
POST   /api/notifications/{id}/read
POST   /api/notifications/mark-all-read
DELETE /api/notifications/{id}
GET    /api/notifications/preferences
PUT    /api/notifications/preferences
```

## 💼 Seller Orders, Earnings & Payouts

```javascript
GET  /api/seller/orders?status=processing&per_page=15
GET  /api/seller/orders/{id}
PUT  /api/seller/orders/{id}/status
GET  /api/seller/earnings
GET  /api/seller/earnings/summary
GET  /api/seller/payouts
POST /api/seller/payouts
{ "amount": 5000 }
```

## 📝 Response Format

### Success Response
```javascript
{
  "success": true,
  "status": "success",
  "status_code": 200,
  "message": "Operation successful",
  "data": { }
}
```

### Error Response
```javascript
{
  "success": false,
  "status": "fail",
  "status_code": 422,
  "message": "Error message",
  "data": { } // Optional structured payload (e.g. validation errors or available_stock)
}
```

## 🔄 Rate Limits

- **Login/Register/Password Reset/2FA Challenge**: 6 requests per minute
- **Email updates**: 3 requests per hour
- **Checkout calculate**: 30 requests per minute
- **Place order / Order cancel**: 10 requests per minute

## 🔗 Related Documentation

- **[Frontend Update Guide](FRONTEND-UPDATE-GUIDE.md)** - Latest shipped changes & step-by-step frontend actions
- **[Backend Contract Status](BACKEND-CONTRACT-STATUS.md)** - Full implementation status tracker
- **[Order & Paystack Guide](FRONTEND-ORDER-PAYMENT-GUIDE.md)** - Checkout & Paystack integration
- **[Category & Room Decoupling](CATEGORY-ROOM-DECOUPLING.md)** - Room-first and category-first browsing
