# Reviews & Moderation System

Manages verified product reviews, 4-aspect ratings, helpful voting, seller/author/admin replies, user flagging, and admin moderation.

**Source files:** [ReviewController.php](../../app/Http/Controllers/ReviewController.php), [ReviewPolicy.php](../../app/Policies/ReviewPolicy.php), [ReviewResource.php](../../app/Http/Resources/ReviewResource.php)

---

## Endpoints

| Method | Path | Auth / Policy | Purpose |
|---|---|---|---|
| `GET` | `/api/products/{product}/reviews` | Public | Paginated active top-level reviews (10/page) with replies, `verified_purchase`, and `helpful_votes` |
| `POST` | `/api/products/{product}/reviews` | `auth:sanctum` | Create review (requires delivered order containing product; 1 top-level review per user/product, `409` duplicate) |
| `PATCH` | `/api/reviews/{id}` | `auth:sanctum` (`ReviewPolicy@update`) | Update review (author or admin) |
| `DELETE` | `/api/reviews/{id}` | `auth:sanctum` (`ReviewPolicy@delete`) | Delete review (author or admin) |
| `POST` | `/api/reviews/{id}/reply` | `auth:sanctum` | Reply to review (allowed only for product's seller, review author, or admin) |
| `POST` | `/api/reviews/{id}/flag` | `auth:sanctum` | Flag review (`{ reason }`; cannot flag own review; non-admin flags keep `status = "active"` until moderated) |
| `POST` | `/api/reviews/{id}/helpful` | `auth:sanctum` | Vote `{ vote: "up" \| "down" }` (`409` if repeating same vote) |
| `POST` | `/api/admin/reviews/{id}/moderate` | `auth:sanctum`, `role:admin` | Set `{ status: "active" \| "flagged" \| "removed" }` (restoring `"active"` clears `flagged_by` & `flag_reason`) |

*(Note: Review endpoints return raw payloads directly rather than wrapping in `{ success, data }`—see `ReviewController.php`.)*

---

## Review Payload Shape (`ReviewResource`)
```json
{
  "id": 14,
  "user": { "id": 8, "username": "ada" },
  "value_for_money": 5,
  "true_to_description": 4,
  "product_quality": 5,
  "shipping": 4,
  "comment": "Solid oak finish",
  "images": [],
  "status": "active",
  "created_at": "2026-12-17T10:00:00.000000Z",
  "replies": [],
  "flagged_by": null,
  "flag_reason": null,
  "overall_rating": 4.5,
  "verified_purchase": true,
  "helpful_votes": 3
}
```
- `verified_purchase`: computed from `delivered` order history (precomputed in bulk on `GET /api/products/{product}/reviews` and `ProductResource::latest_reviews`).
- `images`: normalized as an indexed array (`[]` when empty).

---

## Frontend Integration Notes
1. Expect `{ reviews, pagination }` directly on `GET /api/products/{product}/reviews` (no outer `data` wrapper).
2. `POST /api/products/{product}/reviews` returns `403` unless the user has a `delivered` order containing that product.
3. Show reply controls only when the signed-in user is the product owner, the review author, or an admin.
