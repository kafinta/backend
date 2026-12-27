# Notifications & Email Queue System

Covers user-wide in-app notifications, per-type channel preferences, stock/order alerts, and queued email delivery via Brevo HTTP API.

**Source files:** [NotificationController.php](../../app/Http/Controllers/NotificationController.php), [NotificationService.php](../../app/Services/NotificationService.php), [NotificationResource.php](../../app/Http/Resources/NotificationResource.php), [Notification.php](../../app/Models/Notification.php), [EmailService.php](../../app/Services/EmailService.php)

---

## Endpoints (`auth:sanctum`)

| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/notifications` | Paginated notifications (`?per_page=1..100` default `20`, `?unread_only=1\|0`) + `unread_count` |
| `GET` | `/api/notifications/unread-count` | Fetch `{ unread_count }` |
| `POST` | `/api/notifications/{id}/read` | Mark notification read & return updated `unread_count` |
| `POST` | `/api/notifications/mark-all-read` | Mark all unread notifications read |
| `DELETE` | `/api/notifications/{id}` | Delete notification |
| `GET` | `/api/notifications/preferences` | Fetch per-type `{ email_enabled, app_enabled }` settings |
| `PUT` | `/api/notifications/preferences` | Update `preferences: { [type]: { email_enabled, app_enabled } }` |

*(All notification routes live under `/api/notifications/*` and are accessible to buyers, sellers, and admins.)*

---

## Notification Types & Payloads (`Notification.php`)

Active `Notification` type constants:
- Buyer / order flow: `order_placed`, `order_confirmed`, `order_processing`, `order_shipped`, `order_delivered`, `order_cancelled`, `cart_abandoned`
- Seller alerts: `seller_new_order`, `product_low_stock` (`<= 5` units), `product_out_of_stock` (`0` units), `seller_product_approved`, `seller_product_denied`
- Admin / system: `admin_new_product`, `admin_new_seller`, `system_maintenance`

`NotificationResource` fields:
- `id`, `type`, `title`, `message`, `data` (`action_url` for buyer order alerts uses `/orders/{order_number}`), `is_read`, `is_unread`, `read_at`, `sent_at`, `created_at`, `time_ago`, `icon`, `color`.

---

## Email Queue & Delivery (`EmailService.php`)
- **Transport:** Uses Brevo HTTP API (`MAIL_MAILER=brevo`) in production so cloud deploys do not rely on blocked SMTP ports.
- **Queues:** `high` priority (verification, password reset, 2FA, order confirmation) processed before `default` priority (welcome, notifications, seller updates).
- **Worker:** Supervisor (`conf/supervisor/supervisord.conf` + `scripts/queue-worker.sh`) runs `php artisan queue:work --queue=high,default` co-located inside the Render web service.
- **Cache-resilient tokens:** `EmailService` writes verification & password-reset tokens to both `Cache` and `email_verification_tokens` / `password_reset_tokens` DB tables so links survive container restarts/deploys.

---

## Frontend Integration Notes
1. Point the navbar notification bell and `/notifications` page to `/api/notifications/*` (never `/api/sellers/notifications/*`).
2. Route clicks on `notification.data.action_url` directly in the SPA (buyer order alerts already use `order_number`, e.g., `/orders/ORD...`).
