# Category & Room Decoupling — Migration Guide

This document covers what the previous system looked like, why it changed, and exactly what is different in the new API. It is intended for anyone working from the existing frontend guides who needs to understand what to update.

---

## Background

The original system tied room (location) directly into the classification hierarchy. To browse or list products a client had to supply both a category **and** a room before it could receive subcategories, and products each carried a single room assignment. This forced a rigid browse path and made category-only or room-only browsing impossible.

The new system separates the two concerns:

- **Classification** (`Category → Subcategory → Attributes`) defines what a product *is*.
- **Room context** (`Location`) describes where it might be used, is optional, and allows multiple rooms per product.

Both axes work independently as browse and filter dimensions.

---

## Room Browse Flow

When a user picks a room, the intended experience is a grouped view — products organised by category — rather than a flat grid of unrelated items. A Living Room contains sofas, coffee tables, rugs, lamps, and mirrors; dumping them all in one unsorted list is unusable.

### Recommended two-call pattern

```
1. GET /locations/{id}/categories
     → returns categories that have active products in this room, with product counts
     → use to render section headers and "See all →" links

2. GET /locations/{id}/products?category_id={id}&per_page=6
     → one call per visible category section to populate preview rows
     → user clicking "See all →" navigates to that same URL with higher per_page
```

### Full room page example

```
Living Room
  ├── Furniture  (12)   [Sofa card] [Coffee Table card] [Armchair card]  See all →
  ├── Lighting   (5)    [Pendant card] [Floor Lamp card]                  See all →
  └── Décor      (8)    [Rug card] [Mirror card] [Vase card]              See all →
```

The user can then:
- Click **See all → Furniture in Living Room** → `GET /locations/1/products?category_id=1`
- Apply a **price filter** → append `&min_price=100&max_price=500`
- Apply an **attribute filter** → append `&attributes[4][]=10`
- Switch to **category-first** at any point without losing the room context

No second entry-point selection is required. The room page shows everything immediately; categories and attributes are refinements, not prerequisites.

---

## What the Previous System Looked Like

### Browse path (forced sequence)

```
1. GET /categories                 → pick a category
2. GET /locations                  → pick a room
3. GET /subcategories?category_id=&location_id=   → subcategories at the intersection
4. GET /products?subcategory_id=   → products
```

Skipping either step in steps 1–3 returned an empty or incomplete subcategory list.

### Product schema (old)

```json
{
  "id": 1,
  "name": "Modern Sofa",
  "location": {
    "id": 1,
    "name": "Living Room",
    "slug": "living-room"
  }
}
```

A product had exactly one room, stored as a nullable foreign key column (`location_id`) on the products table.

### Seller product creation (old)

```json
POST /api/products/basic-info
{
  "name": "Modern Sofa",
  "subcategory_id": 1,
  "location_id": 1,
  ...
}
```

### Attribute schema (old)

Attributes had no type information. Every attribute was implicitly an option-picker. There was no flag to indicate which attributes should appear in the filter sidebar vs the full specification form.

```json
{
  "id": 4,
  "name": "Design",
  "is_variant_generator": false,
  "values": [{ "id": 10, "name": "Chesterfield" }]
}
```

### Subcategory attribute pivot (old columns)

```
subcategory_id | attribute_id | is_required | display_order | sort_order | help_text
```

---

## What Changed

### 1. Product room tagging: single → many

**Old:** `products.location_id` — a nullable integer foreign key. One room per product.

**New:** `product_locations` pivot table — many-to-many. A product can belong to zero or more rooms.

| Table/Field | Old | New |
|---|---|---|
| `products.location_id` | existed | **removed** |
| `product_locations` pivot | did not exist | **created** |

### 2. Attributes: added `value_type`

**Old:** All attributes were option-pickers implicitly.

**New:** `attributes.value_type` enum column (`options` \| `number` \| `text`). Default is `options` — existing attributes are unaffected.

| `value_type` | Meaning | Input to show | Submit field |
|---|---|---|---|
| `options` | Fixed set of choices | Select / chip list | `value_id` |
| `number` | Numeric measurement | Number input | `custom_value` |
| `text` | Free text | Text input | `custom_value` |

### 3. Subcategory attribute pivot: added `is_filterable`

**Old pivot columns:** `is_required`, `display_order`, `sort_order`, `help_text`

**New pivot columns:** same + `is_filterable` (boolean, default `false`)

`is_filterable: true` means this attribute should appear in the marketplace filter sidebar. `is_required: true` means the seller must fill it in before publishing.

### 4. Product attribute values pivot: added `attribute_id` and `custom_value`

**Old:** `product_attribute_values(product_id, attribute_value_id)`

**New:** `product_attribute_values(product_id, attribute_id, attribute_value_id, custom_value)`

- `attribute_id` — stored directly so non-option attributes can be queried without joining `attribute_values`
- `attribute_value_id` — now nullable; null for `number`/`text` type attributes
- `custom_value` — stores the raw value for `number`/`text` attributes

### 5. Subcategory queries: location gate removed

The `location_id` parameter on `GET /subcategories` previously filtered results. It now has no effect on the result set. A deprecation message is returned in `data.meta.deprecated` if the parameter is sent, so stale clients surface the issue without breaking.

### 6. New browse routes

Two convenience routes were added so the frontend can reach products from either entry point with a single request:

```
GET /api/categories/{id}/products
GET /api/locations/{id}/products
```

Both accept all the same query parameters as `GET /api/products`.

---

## API Changes

### `GET /subcategories`

| Behaviour | Old | New |
|---|---|---|
| `?category_id=` | Filtered by category | Same — still works |
| `?location_id=` | Filtered by room | **Ignored.** Returns full category results + `meta.deprecated` notice |

Old response (when both params sent):
```json
{ "data": { "category": "Furniture", "location": "Living Room", "subcategories": [...] } }
```

New response (location_id ignored):
```json
{
  "data": {
    "category": "Furniture",
    "subcategories": [...],
    "meta": {
      "deprecated": "The location_id filter on /subcategories is deprecated and has no effect. Use GET /products?location_id={id} or GET /locations/{id}/products."
    }
  }
}
```

---

### `GET /subcategories/{id}`

Unchanged structurally. The `attributes` array now carries additional pivot fields:

**Old attribute shape in subcategory response:**
```json
{
  "id": 4,
  "name": "Design",
  "slug": "design",
  "is_variant_generator": false,
  "help_text": "Select the sofa design type.",
  "values": [{ "id": 10, "name": "Chesterfield" }]
}
```

**New attribute shape:**
```json
{
  "id": 4,
  "name": "Design",
  "slug": "design",
  "value_type": "options",
  "is_variant_generator": false,
  "is_required": false,
  "is_filterable": false,
  "display_order": 0,
  "help_text": "Select the sofa design type.",
  "values": [{ "id": 10, "name": "Chesterfield" }]
}
```

---

### `GET /attributes/subcategory/{subcategoryId}`

Same endpoint, richer response. Added fields per attribute: `value_type`, `is_required`, `is_filterable`.

This is now the **single source of truth** for both the seller attribute form and the marketplace filter sidebar. Build both from this one call.

**Old usage:** used to populate the seller form only, assumed all inputs were option-pickers.

**New usage:**
```
for each attribute:
  if value_type === 'options'  → render option picker, submit value_id
  if value_type === 'number'   → render number input, submit custom_value
  if value_type === 'text'     → render text input, submit custom_value
  mark required if is_required === true

for filter sidebar:
  only show attributes where is_filterable === true
```

---

### `GET /products`

New optional filter parameters added. No existing parameters removed.

| Parameter | Old | New |
|---|---|---|
| `subcategory_id` | Supported (single or array) | Unchanged |
| `location_id` | Supported (single integer, filtered on `products.location_id`) | **Changed** — now filters via the `product_locations` pivot. Accepts single integer or array `location_id[]=1&location_id[]=2` |
| `category_id` | Not supported | **New** — filters all products in that category |
| `attributes[n][]` | Supported by attribute name or numeric value ID | **Extended** — also supports stable attribute ID keys and range queries for number/text attributes (see below) |

**Attribute filter — new stable ID format:**
```
# Option values by attribute ID (preferred over name-based)
GET /products?attributes[4][]=10&attributes[4][]=11

# Number/text range by attribute ID
GET /products?attributes[20][min]=80&attributes[20][max]=120
```

**`filters` block in response — new `available_attributes` logic:**

Old: only populated when `subcategory_id` was in the request.

New: also populated when `category_id` is in the request (uses all subcategories of that category). Only attributes with `is_filterable: true` are included.

```json
"filters": {
  "available_locations": [...],
  "available_attributes": [
    {
      "id": 4,
      "name": "Design",
      "value_type": "options",
      "values": [{ "id": 10, "name": "Chesterfield" }]
    }
  ],
  "price_range": { "min": 89.99, "max": 2199.99 }
}
```

---

### `GET /products/{id}` and `GET /products/slug/{slug}`

**Old response — `location` field:**
```json
{
  "location": {
    "id": 1,
    "name": "Living Room",
    "slug": "living-room",
    "image_path": "..."
  }
}
```
(Could also be `null` if the product had no room assigned.)

**New response — `locations` field:**
```json
{
  "locations": [
    { "id": 1, "name": "Living Room", "slug": "living-room", "image_path": "..." },
    { "id": 3, "name": "Home Office", "slug": "home-office",  "image_path": "..." }
  ]
}
```
Always an array. Empty array if no rooms are assigned.

**Old attribute shape in product response:**
```json
{
  "attributes": [
    {
      "id": 1,
      "name": "Color",
      "value": { "id": 5, "name": "Gray", "representation": { "hex": "#808080" } }
    }
  ]
}
```

**New attribute shape — `value_type` and `custom_value` added:**
```json
{
  "attributes": [
    {
      "id": 1,
      "name": "Color",
      "value_type": "options",
      "value": {
        "id": 5,
        "name": "Gray",
        "representation": { "hex": "#808080" },
        "custom_value": null
      }
    },
    {
      "id": 20,
      "name": "Seat Depth",
      "value_type": "number",
      "value": {
        "id": null,
        "name": null,
        "representation": null,
        "custom_value": "92"
      }
    }
  ]
}
```

---

### `GET /products` — list items

Same change as the detail endpoint. Each product in the list now has `locations` (lightweight — IDs and names only):

**Old:**
```json
{ "id": 1, "name": "...", "location": "Living Room" }
```
(The list resource previously serialised the location name as a plain string.)

**New:**
```json
{
  "id": 1,
  "name": "...",
  "locations": [
    { "id": 1, "name": "Living Room" }
  ]
}
```

---

### `POST /products/basic-info` (seller)

**Old request:**
```json
{
  "name": "Modern Sofa",
  "description": "...",
  "price": 1299.99,
  "subcategory_id": 1,
  "location_id": 1,
  "manage_stock": true,
  "stock_quantity": 10
}
```

**New request:**
```json
{
  "name": "Modern Sofa",
  "description": "...",
  "price": 1299.99,
  "subcategory_id": 1,
  "location_ids": [1, 3],
  "manage_stock": true,
  "stock_quantity": 10
}
```

- `location_id` (integer) → `location_ids` (array of integers)
- `location_ids` is optional. Omitting it creates the product with no room tags.
- Passing `location_ids: []` explicitly clears all room tags on update.

---

### `PUT /products/{id}/basic-info` (seller)

Same change as create. `location_id` → `location_ids[]`.

**Update behaviour:**
- If `location_ids` key is **absent** from the request body — existing room tags are preserved.
- If `location_ids` key is **present** (including as an empty array) — room tags are replaced with the new set.

---

### `POST /products/{id}/attributes` (seller)

**Old request — all attributes used `value_id`:**
```json
{
  "attributes": [
    { "attribute_id": 1, "value_id": 5 },
    { "attribute_id": 4, "value_id": 10 }
  ]
}
```

**New request — `value_id` for options, `custom_value` for number/text:**
```json
{
  "attributes": [
    { "attribute_id": 1,  "value_id": 5    },
    { "attribute_id": 4,  "value_id": 10   },
    { "attribute_id": 20, "custom_value": "92" }
  ]
}
```

Rules:
- For `value_type: "options"` — `value_id` is required. `custom_value` must be absent.
- For `value_type: "number"` — `custom_value` must be a numeric string. `value_id` must be absent.
- For `value_type: "text"` — `custom_value` must be a non-empty string. `value_id` must be absent.
- This call replaces the full attribute set. Send all attributes in one call.

---

### New endpoints

| Method | Path | Description |
|---|---|---|
| `GET` | `/api/categories/{id}/products` | Browse products by category. Accepts all `GET /products` params. |
| `GET` | `/api/locations/{id}/products` | Browse products by room. Accepts all `GET /products` params. |
| `GET` | `/api/locations/{id}/categories` | Categories that have active products in this room, with counts. |
| `POST` | `/api/attributes/subcategory/{id}/attach` | Attach attributes to a subcategory with schema flags. Admin use. |

#### `GET /locations/{id}/categories`

Returns only categories that have at least one active product tagged to this room, ordered alphabetically, each with a `product_count`. Use this to build section headers on a room page before fetching per-category product rows.

```json
GET /api/locations/1/categories

{
  "success": true,
  "data": {
    "location": {
      "id": 1,
      "name": "Living Room",
      "slug": "living-room",
      "image_path": "/storage/locations/living-room.jpg"
    },
    "categories": [
      { "id": 1, "name": "Décor",      "slug": "decor",      "image_path": "...", "product_count": 8  },
      { "id": 2, "name": "Furniture",  "slug": "furniture",  "image_path": "...", "product_count": 12 },
      { "id": 3, "name": "Lighting",   "slug": "lighting",   "image_path": "...", "product_count": 5  }
    ]
  }
}
```

#### `POST /attributes/subcategory/{id}/attach`

Requires auth. Used by admin to define which attributes belong to a subcategory and configure their flags.

```json
{
  "attributes": [
    {
      "attribute_id": 4,
      "is_required": false,
      "is_filterable": true,
      "display_order": 1,
      "help_text": "Select the sofa design type."
    }
  ]
}
```

---

## Unchanged

The following are identical to the previous system and require no frontend changes:

- Authentication (login, register, OAuth, 2FA, password reset, email verification)
- User profile
- Cart and checkout
- Orders and payments (Paystack)
- Reviews
- Seller onboarding
- Inventory management
- Variants
- `GET /categories` — same shape
- `GET /locations` — same shape
- `GET /products/{id}/attributes` — same endpoint (now includes `value_type` and `custom_value` per attribute, additive)
- Notifications
- `GET /subcategories/filter?category=` — still works, location slug parameter is silently ignored

---

## Summary Checklist for Frontend

Use this to audit existing code before merging.

- [ ] **Room page** — use `GET /locations/{id}/categories` to build section headers, then `GET /locations/{id}/products?category_id={id}` per section for product rows
- [ ] **Product detail pages** — rename `product.location` → `product.locations` (now an array)
- [ ] **Product list cards** — rename `product.location` → `product.locations[0]?.name` or render all
- [ ] **Seller create product form** — rename field `location_id` → `location_ids[]` (multi-select)
- [ ] **Seller edit product form** — same rename; pass empty array to clear rooms
- [ ] **Seller attribute form** — fetch schema from `GET /attributes/subcategory/{id}`, branch on `value_type`, use `custom_value` for number/text inputs
- [ ] **Product attribute display** — handle `custom_value` on `value_type: number` and `value_type: text` rows (no `value.name`)
- [ ] **Subcategory fetching** — remove `location_id` parameter; fetch by `category_id` alone
- [ ] **Browse flow** — `GET /products?category_id=` and `GET /products?location_id[]=` are now valid standalone entry points
- [ ] **Filter sidebar** — drive from `is_filterable` flag in `GET /attributes/subcategory/{id}`; add range inputs for `value_type: number`
- [ ] **Attribute filter requests** — prefer stable ID format `attributes[{id}][]=` over name-based format
- [ ] **`filters.ts` or equivalent** — remove forced `category_id + location_id → subcategory` pre-fetch; subcategory fetch only needs `category_id`
