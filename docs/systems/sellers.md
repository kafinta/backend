# Sellers, Onboarding, KYC & Payouts System

Covers becoming a seller, SMS OTP phone ownership verification, Paystack bank lookup/resolution, private KYC document review, seller earnings, and payouts.

**Source files:** [SellerController.php](../../app/Http/Controllers/SellerController.php), [PayoutController.php](../../app/Http/Controllers/PayoutController.php), [PayoutService.php](../../app/Services/PayoutService.php), [SmsOtpService.php](../../app/Services/SmsOtpService.php), [PaystackPaymentService.php](../../app/Services/PaystackPaymentService.php)

---

## Onboarding & Verification Rules (Option C)
1. **Store activation (`seller` role):** Requires **Email verification + Business Profile (`business_category_id`) + Seller Agreement**. Phone OTP does **not** block initial store onboarding.
2. **Verified badge (`is_verified`):** Stays `false` after onboarding completion and is set to `true` only when an admin approves KYC (`POST /api/admin/kyc/{seller}/approve`).
3. **High-risk action gates:**
   - Saving bank payout details (`POST /api/seller/update-payment-info`) requires a **verified phone (`phone_verified_at`)**. Changing `phone_number` in `onboard` or `update-profile` clears `phone_verified_at` until the new number is verified.
   - Requesting a payout (`POST /api/seller/payouts`) requires **verified phone + approved KYC + saved bank details**.

---

## Endpoints

### Seller Onboarding & Phone OTP (`auth:sanctum`)
| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/seller/progress` | Progress steps (`required_steps`, `optional_steps`), `onboarding_completed`, `is_verified`, `phone_verified`, `kyc_approved`, `payout_eligible` |
| `POST` | `/api/seller/onboard` | **Consolidated:** save business profile + agreement in one call and activate `seller` role when email is verified |
| `POST` | `/api/seller/update-profile` | Granular business profile update |
| `POST` | `/api/seller/accept-agreement` | Granular agreement acceptance (`agreement_accepted: true`, `agreement_version`) |
| `POST` | `/api/seller/send-phone-otp` | Dispatch 6-digit OTP (`throttle:sms-otp-send`, 3 req / 5 min) |
| `POST` | `/api/seller/verify-phone` | Verify 6-digit SMS OTP (`throttle:sms-otp-verify`, 10 req / 5 min) |
| `POST` | `/api/seller/verify-kyc` | Submit `id_type`, `id_number?`, and 1–2 `id_document` files (`local` private disk, `kyc_status = "pending"`) |
| `GET` | `/api/seller/banks` | List Paystack-supported Nigerian banks (`?country=nigeria`, cached 12h) |
| `POST` | `/api/seller/resolve-bank` | Verify NUBAN account holder via Paystack (`throttle:20,1`) |
| `POST` | `/api/seller/update-payment-info` | Save NGN bank transfer payout account (PayPal removed; requires `phone_verified_at`) |
| `POST` | `/api/seller/update-social-media` | Optional social handles/URLs |
| `POST` | `/api/seller/complete-onboarding` | Finalize onboarding when using granular endpoints |
| `GET` | `/api/sellers/{seller}` | View seller profile (owner or `admin`, `role:seller\|admin`) |
| `GET` | `/api/sellers/{seller}/document` | Download private KYC file (`?index=0\|1`, owner or `admin`, `role:seller\|admin`) |

### Earnings & Payouts (`auth:sanctum`, `role:seller|admin`)
| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/seller/earnings/summary` | `{ available, pending, processing_payouts, paid_out, total_gross, total_fees, total_net }` |
| `GET` | `/api/seller/earnings` | Paginated `SellerEarning` history (`?per_page=`) |
| `GET` | `/api/seller/payouts` | Paginated payout withdrawal requests (`?per_page=`) |
| `POST` | `/api/seller/payouts` | Request withdrawal (`{ amount? }` — defaults to full `available`; requires verified phone + KYC approval + bank details) |

### Admin Review Queues (`auth:sanctum`, `role:admin`)
| Method | Path | Purpose |
|---|---|---|
| `GET` | `/api/admin/kyc/pending` | Paginated sellers awaiting KYC review (`?per_page=`, sensitive fields hidden) |
| `POST` | `/api/admin/kyc/{seller}/approve` | Approve KYC (`kyc_status = "approved"`, `is_verified = true`) |
| `POST` | `/api/admin/kyc/{seller}/reject` | Reject KYC (`{ reason }`, keeps existing `is_verified`) |
| `GET` | `/api/admin/payouts/pending` | Paginated `pending` / `processing` payouts |
| `POST` | `/api/admin/payouts/{payout}/process` | Move payout `pending` → `processing` |
| `POST` | `/api/admin/payouts/{payout}/complete` | Mark payout `completed` and settle available earnings |
| `POST` | `/api/admin/payouts/{payout}/fail` | Mark payout `failed` (`{ reason }`) releasing reserved balance |

---

## Key Request & Response Contracts

### Consolidated Onboarding (`POST /api/seller/onboard`)
```json
{
  "business_name": "Kafinta Craft",
  "business_description": "Handcrafted dining & living furniture",
  "business_address": "12 Admiralty Way",
  "city": "Lekki",
  "state": "Lagos",
  "business_category_id": 1,
  "years_in_business": 4,
  "business_website": "https://kafintacraft.ng",
  "phone_number": "+2348012345678",
  "agreement_accepted": true,
  "agreement_version": "1.0"
}
```
- `business_category_id` (canonical ID from `GET /api/categories`) or a matching category name/slug in `business_category` is required; arbitrary free text returns `422`. Response syncs both `business_category_id` and `business_category` and loads `category: { id, name, slug }`.
- Response `data`: `{ seller, onboarding_completed, is_seller, is_verified, missing_required_steps, pending_optional_steps }`.

### SMS OTP Flow (`send-phone-otp` → `verify-phone`)
- `POST /api/seller/send-phone-otp` body: `{ "phone_number": "+2348012345678" }` (falls back to saved seller/user phone if omitted). Returns `{ phone_number, expires_at, driver }` (`driver`: `"log"` in local/staging writing code to `laravel.log`, `"termii"` in production).
- `POST /api/seller/verify-phone` body: `{ "phone_number": "+2348012345678", "verification_code": "123456" }` (6 digits, max 5 failed attempts).

### Bank Lookup & Payout Setup
- `GET /api/seller/banks` → `{ banks: [{ name, code, slug, type }] }`.
- `POST /api/seller/resolve-bank` `{ "account_number": "0123456789", "bank_code": "058" }` → `{ account_number, account_name, bank_id }`.
- `POST /api/seller/update-payment-info` `{ "bank_name": "Guaranty Trust Bank", "bank_code": "058", "bank_account_number": "0123456789", "bank_account_name": "..." }` — omits `bank_account_name` or passes `verify_with_paystack: true` to auto-resolve from Paystack. Rejects `paypal` with `422`.

---

## Frontend Integration Notes
1. Validation failures across `SellerController` return field-keyed `errors` (`422`), so bind errors directly to inputs.
2. Fetch KYC documents exclusively via `GET /api/sellers/{seller}/document?index=0|1` with credentials; never link to `/storage/seller-documents/...`.
3. On the payouts screen, check `GET /api/seller/progress` (`phone_verified`, `kyc_approved`, `payout_eligible`) and guide the seller through Phone OTP + KYC before allowing bank setup or withdrawals.
