# Catalogue & Taxonomy System

Manages marketplace categories, subcategories, rooms (`locations`), and dynamic subcategory attribute schemas.

**Source files:** [CategoryController.php](../../app/Http/Controllers/CategoryController.php), [SubcategoryController.php](../../app/Http/Controllers/SubcategoryController.php), [LocationController.php](../../app/Http/Controllers/LocationController.php), [AttributeController.php](../../app/Http/Controllers/AttributeController.php), [AttributeValueController.php](../../app/Http/Controllers/AttributeValueController.php)

---

## Access Control
- All `GET` reads on categories, locations, subcategories, attributes, and attribute values are **public**.
- All writes (`POST`, `PUT`, `PATCH`, `DELETE`) and `POST /api/attributes/subcategory/{subcategoryId}/attach` require `auth:sanctum` + `role:admin`.
- Category, subcategory, and location images upload to the `public` disk (`/storage/categories/...`, `/storage/subcategories/...`, `/storage/locations/...`).

---

## Endpoints

### Categories, Subcategories & Rooms (`locations`)
| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `/api/categories` | Public | List all categories (intentionally unpaginated) |
| `GET` | `/api/categories/{id}` / `/slug/{slug}` | Public | Category with subcategories |
| `GET` | `/api/categories/{categoryId}/products` | Public | Browse products in category |
| `POST/PUT/DELETE` | `/api/categories*` | `admin` | Manage categories (`name`, `image_path`) |
| `GET` | `/api/locations` | Public | List all rooms/locations (intentionally unpaginated) |
| `GET` | `/api/locations/{id}` / `/slug/{slug}` | Public | Room detail |
| `GET` | `/api/locations/{locationId}/categories` | Public | Categories with active products in room (`[{ id, name, slug, image_path, product_count }]`) |
| `GET` | `/api/locations/{locationId}/products` | Public | Browse products tagged with room |
| `POST/PUT/DELETE` | `/api/locations*` | `admin` | Manage rooms |
| `GET` | `/api/subcategories` | Public | List subcategories |
| `GET` | `/api/subcategories/{id}` / `/slug/{slug}` | Public | Subcategory detail |
| `GET` | `/api/subcategories/filter` | Public | Filter subcategories by category/location slug (`location` deprecated) |
| `POST/PUT/DELETE` | `/api/subcategories*` | `admin` | Manage subcategories |

### Attributes & Subcategory Schemas
| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `/api/attributes` | Public | Paginated attributes (`?is_variant_generator=`, `?value_type=`, `?per_page=`) |
| `GET` | `/api/attributes/{id}` / `/slug/{slug}` | Public | Attribute with values |
| `GET` | `/api/attributes/{attribute}/values` | Public | List option values for attribute |
| `GET` | `/api/attributes/subcategory/{subcategoryId}` | Public | Subcategory attribute schema (`value_type`, `is_required`, `is_filterable`, `values[]`) |
| `POST` | `/api/attributes/validate/{subcategoryId}` | Public | Validate a combination of attribute selections |
| `POST/PUT/DELETE` | `/api/attributes*`, `/api/attributes/{id}/values*` | `admin` | Manage attributes & option values |
| `POST` | `/api/attributes/subcategory/{subcategoryId}/attach` | `admin` | Attach attribute schema rules to a subcategory |

---

## Frontend Integration Notes
1. Categories and rooms are completely decoupled (`CATEGORY-ROOM-DECOUPLING`): a product belongs to one `subcategory_id` (and derived category) and can be tagged with any set of `location_ids[]` (many-to-many).
2. Always drive both **Seller Product Step 2 (Attributes)** and **Marketplace Filter Sidebars** from `GET /api/attributes/subcategory/{subcategoryId}`:
   - `value_type === "options"` → select from `values[]` (`value_id`), rendering optional color/texture swatches from `representation`.
   - `value_type === "number" | "text"` → render free input (`custom_value`).
   - Enforce `is_required === true` before allowing product publish.
3. Also use `GET /api/categories` to populate the `business_category_id` selector on seller onboarding.
