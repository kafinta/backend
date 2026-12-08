# Dashboard Implementation Guide

## Overview

The dashboard is composed of independent API endpoints called in parallel rather than a single aggregated endpoint.

## Buyer Dashboard

1. **User Profile:** `GET /api/user/profile`
2. **Orders (paginated, optional `?status=`):** `GET /api/orders?per_page=5` → `data.orders`, `data.pagination`
3. **Notifications:** `GET /api/notifications?per_page=5` and `GET /api/notifications/unread-count`

```javascript
const [userProfile, orders, notifications, unreadCount] = await Promise.all([
  fetch('/api/user/profile', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/orders?per_page=5', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/notifications?per_page=5', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/notifications/unread-count', { credentials: 'include' }).then(r => r.json()),
]);
```

## Seller Dashboard

1. **Seller Profile:** `GET /api/sellers/{id}`
2. **Product Statistics:** `GET /api/products/my-stats`
3. **Seller Orders:** `GET /api/seller/orders?per_page=5` *(supports optional `?status=` and `?per_page=`; legacy `/api/sellers/seller/orders` also remains active)*
4. **Seller Earnings Summary:** `GET /api/seller/earnings/summary`
5. **Inventory Summary:** `GET /api/inventory/summary`
6. **My Products:** `GET /api/products/my-products` *(returns 10 per page)*

```javascript
const [sellerProfile, productStats, orders, earningsSummary, inventory, products] = await Promise.all([
  fetch('/api/sellers/{sellerId}', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/products/my-stats', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/seller/orders?per_page=5', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/seller/earnings/summary', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/inventory/summary', { credentials: 'include' }).then(r => r.json()),
  fetch('/api/products/my-products', { credentials: 'include' }).then(r => r.json()),
]);
```

## Notes

- All dashboard endpoints require authentication (`auth:sanctum,web` or `auth:sanctum`).
- Seller dashboard endpoints additionally require `role:seller` or `role:seller|admin`.
- Responses follow `{ success, status, status_code, message, data }`.
