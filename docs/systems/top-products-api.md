# Top, Trending & Featured Products API Documentation

## Overview

Dedicated public home-page product endpoints returning up to 10 active products formatted with `ProductListResource`:
- **Top Products** (`GET /api/products/top`) — ranked by total non-cancelled sales volume
- **Trending Products** (`GET /api/products/trending`) — ranked by sales volume in the last 14 days
- **Featured Products** (`GET /api/products/featured`) — `is_featured = true`, ranked by total sales volume

---

## Endpoints

- `GET /api/products/top`
- `GET /api/products/trending`
- `GET /api/products/featured`

**Response (`200`) — all three share the same `ProductListResource` item shape:**
```json
{
  "success": true,
  "status": "success",
  "status_code": 200,
  "message": "Top products retrieved successfully",
  "data": {
    "products": [
      {
        "id": 1,
        "name": "Modern Sofa",
        "slug": "modern-sofa",
        "short_description": "Three-seater linen sofa...",
        "price": 180000,
        "previous_price": 200000,
        "discountPrice": 180000,
        "discount_type": "percent",
        "discount_value": "10.00",
        "has_active_discount": true,
        "discount_amount": 20000,
        "discounted_price": 180000,
        "is_featured": true,
        "stock_quantity": 8,
        "manage_stock": true,
        "is_in_stock": true,
        "is_out_of_stock": false,
        "image": "/storage/products/1/cover.jpg",
        "images": [{ "id": 1, "url": "http://localhost:8000/storage/products/1/cover.jpg" }],
        "seller_name": "Kafinta Studio",
        "category": "Sofas",
        "subcategory": "Sofas",
        "active_reviews_count": 4,
        "overall_rating": 4.75,
        "sales_count": 12,
        "locations": [{ "id": 1, "name": "Living Room" }],
        "created_at": "2026-11-01T10:00:00.000000Z",
        "updated_at": "2026-11-01T10:00:00.000000Z"
      }
    ],
    "count": 10
  }
}
```
