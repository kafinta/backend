# Products, Variants & Inventory System

Covers public product search/ranking/filtering, step-by-step seller product creation & publishing, variants and variant images, discounts, and inventory stock management.

**Source files:** [ProductController.php](../../app/Http/Controllers/ProductController.php), [ProductService.php](../../app/Services/ProductService.php), [VariantController.php](../../app/Http/Controllers/VariantController.php), [InventoryController.php](../../app/Http/Controllers/InventoryController.php), [ProductListResource.php](../../app/Http/Resources/ProductListResource.php), [ProductResource.php](../../app/Http/Resources/ProductResource.php)

---

## Endpoints

### Public Discovery
| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/products` | Unified marketplace search, filtering, and ranking |
| `GET` | `/api/products/top` | Top-selling/rated active products |
| `GET` | `/api/products/trending` | Trending active products |
| `GET` | `/api/products/featured` | Featured active products |
| `GET` | `/api/products/{product}` | Product detail (`404` for `draft`/`paused`/`denied` unless owner or admin) |
| `GET` | `/api/products/slug/{slug}` | Product detail by slug (same visibility guard) |
| `GET` | `/api/products/{product}/attributes` | Selected attributes & values |
| `GET` | `/api/products/{productId}/variants` | Variants list (`403` for non-active products unless owner/admin) |
| `GET` | `/api/products/variants/{id}` | Single variant detail (`403` for non-active unless owner/admin) |

### Seller Product Wizard & Management (`auth:sanctum,web`, `role:seller|admin`)
| Method | Path | Purpose |
|---|---|---|
| `POST` | `/api/products/basic-info` | Step 1: create product (`status`: `draft\|active` only; `price > 0`; optional `location_ids[]`, max 10 images) |
| `PUT` | `/api/products/{product}/basic-info` | Update basic info, discount, `location_ids[]`, `images[]`, `delete_image_ids[]` (unique slug regeneration) |
| `POST` | `/api/products/{product}/attributes` | Step 2: attach `attributes: [{ attribute_id, value_id? , custom_value? }]` |
| `POST` | `/api/products/{product}/images` | Step 3: upload `images[]` (enforces 10-image cap per product) |
| `POST` | `/api/products/{product}/publish` | Publish product (validates every `is_required` subcategory attribute has a value) |
| `PATCH` | `/api/products/{product}/status` | Update status |
| `PATCH` | `/api/products/bulk-status` | Bulk set `active` or `paused` on `product_ids[]` |
| `PUT` / `DELETE` | `/api/products/{product}/discount` | Set or remove `percent`/`fixed` discount |
| `DELETE` | `/api/products/{product}` | Delete product |
| `DELETE` | `/api/images/{imageId}` | Delete image |
| `GET` | `/api/products/my-products` | Seller's paginated products (`?status=`, `?stock_status=`, `?sort_by=`, etc.) |
| `GET` | `/api/products/my-stats` | Seller product counts/stats |

### Variants & Inventory (`auth:sanctum,web`, `role:seller|admin`)
| Method | Path | Purpose |
|---|---|---|
| `POST` | `/api/products/{productId}/variants` | Create variant |
| `PUT` / `DELETE` | `/api/products/variants/{id}` | Update or delete variant |
| `POST` | `/api/products/variants/batch/update` | Batch update variants |
| `POST` | `/api/products/variants/{id}/images` | Upload variant `images[]` |
| `DELETE` | `/api/products/variants/{id}/images/{imageId}` | Delete variant image |
| `GET` | `/api/inventory/summary` | Seller stock summary |
| `GET` | `/api/inventory/out-of-stock/products` | Out-of-stock seller products |
| `GET` | `/api/inventory/out-of-stock/variants` | Out-of-stock seller variants |
| `POST` | `/api/inventory/products/{product}/adjust` | Adjust stock by signed `quantity` (`422` if below `0`; triggers low/out-of-stock notifications) |
| `POST` | `/api/inventory/variants/{variant}/adjust` | Adjust variant stock (`422` if below `0`) |
| `POST` | `/api/inventory/bulk-adjust` | Bulk stock adjustment |
| `POST` | `/api/inventory/products/{product}/manage-stock` | Toggle `manage_stock` |

---

## Marketplace Search & Resource Shapes

### `GET /api/products` Query Parameters
All filters are independent and combinable:
- `search` or `keyword`, `category_id`, `subcategory_id` (int or array), `location_id` (int or array), `min_price` / `max_price` (evaluated against active discounted price), `is_featured` (`0|1`), `seller_id`, `stock_status` (`in_stock|out_of_stock`), `attributes[attrId][]`, `sort_by` (`name|price|created_at|updated_at|relevance|top|trending`), `sort_direction` (`asc|desc`), `per_page` (`1..100`).

### `ProductListResource` Highlights
Includes discount pricing (`price` = effective price, `previous_price`, `has_active_discount`), stock booleans, `seller_name`, `subcategory`, `locations: [{ id, name }]`, `active_reviews_count`, `overall_rating`, and `sales_count` (pre-aggregated in SQL).

### `ProductResource` Highlights
Adds full `description`, `category`, `subcategory`, `locations[]`, `images[]`, `variants[]` (with `price`, `stock_quantity`, `is_in_stock`, `images[]`, `attributes[]`), `attributes[]`, draft `completion_status` / `next_step` / `progress_percentage`, `review_summary`, and eager-loaded `latest_reviews` (top 3 active parent reviews with `verified_purchase` & normalized `images[]`).

---

## Frontend Integration Notes
1. Render room chips and ratings/sales directly on product cards from `GET /api/products` without firing per-card detail requests.
2. On product detail pages, drive price, stock badge, and gallery from the selected item in `product.variants[]`, passing `variant_id` to cart endpoints when a variant is chosen.
3. Creating products rejects `status: "inactive"` (`draft|active` only) and `price <= 0`; publishing returns `422` naming any missing required subcategory attributes.
4. Inventory adjustments fire `product_low_stock` (`<= 5` units) and `product_out_of_stock` (`0` units) alerts when thresholds are crossed downward.
