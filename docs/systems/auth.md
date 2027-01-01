# Auth & Account System

Handles user registration, Sanctum cookie/session authentication, email verification, password reset, email-based 2FA (including login challenge), Google/OAuth social login, and user profile management.

**Source files:** [UserController.php](../../app/Http/Controllers/UserController.php), [SocialAuthController.php](../../app/Http/Controllers/SocialAuthController.php), [EmailService.php](../../app/Services/EmailService.php), [UserAccountResource.php](../../app/Http/Resources/UserAccountResource.php)

---

## Endpoints

### Authentication & Session
| Method | Path | Auth / Throttle | Purpose |
|---|---|---|---|
| `GET` | `/sanctum/csrf-cookie` | Public | Initialize CSRF cookie before stateful mutations |
| `POST` | `/api/user/signup` | Public (`6/min`) | Create customer account, queue verification email, start normal session (`remember = false`) |
| `POST` | `/api/user/login` | Public (`6/min`, 5-attempt lockout) | Authenticate or return `requires_2fa: true` + `challenge_token` |
| `POST` | `/api/user/logout` | `auth:sanctum,web` | Destroy current session / token |
| `POST` | `/api/logout` | `auth:sanctum,web` | Alias for logout |

### Email Verification & Update
| Method | Path | Auth | Purpose |
|---|---|---|---|
| `POST` | `/api/verify-email/token` | Public | Verify email by `token` (DB + cache backed) |
| `GET` | `/api/verify-email/{token}` | Public | Verify email via link token |
| `POST` | `/api/verify-email/code` | Public | Verify email using 6-char `code` |
| `POST` | `/api/user/resend-verification-email` | `auth:sanctum,web` (`6/min`) | Resend verification email |
| `GET` | `/api/user/email-verification-status` | `auth:sanctum,web` (`6/min`) | Check `{ email_verified, email }` |
| `PATCH` | `/api/user/update-email` | `auth:sanctum,web` (`3/60m`) | Change email & send fresh verification token |

### Two-Factor Authentication (2FA)
| Method | Path | Auth / Throttle | Purpose |
|---|---|---|---|
| `POST` | `/api/2fa/challenge` | Public (`6/min`) | Complete login using `{ challenge_token, code }` (6-digit email code or recovery code) |
| `POST` | `/api/2fa/enable` | `auth:sanctum,web` | Enable 2FA and receive 8 recovery codes |
| `POST` | `/api/2fa/disable` | `auth:sanctum,web` | Disable 2FA (requires `password`) |
| `POST` | `/api/2fa/verify` | `auth:sanctum,web` | Verify 6-digit 2FA `code` when already authenticated |
| `POST` | `/api/2fa/recovery-codes` | `auth:sanctum,web` | Retrieve recovery codes (requires `password`) |

### Password Reset
| Method | Path | Auth / Throttle | Purpose |
|---|---|---|---|
| `POST` | `/api/forgot-password` | Public (`6/min`) | Send reset token + 6-digit code via email |
| `POST` | `/api/verify-reset-token` | Public (`6/min`) | Check whether reset `token` is valid |
| `POST` | `/api/verify-reset-code` | Public (`6/min`) | Check whether reset `code` + `email` are valid |
| `POST` | `/api/reset-password/token` | Public (`6/min`) | Reset password via `token` + `password` |
| `POST` | `/api/reset-password/code` | Public (`6/min`) | Reset password via `email` + `code` + `password` |

### Profile & OAuth
| Method | Path | Auth | Purpose |
|---|---|---|---|
| `GET` | `/api/user/profile` | `auth:sanctum,web` | Fetch current user (`UserAccountResource`) |
| `PUT` | `/api/user/profile` | `auth:sanctum,web` | Update profile fields |
| `POST` | `/api/user/profile/upload-picture` | `auth:sanctum,web` | Upload `profile_picture` (`jpeg,png,jpg,gif`, max `2048` KB) |
| `GET` | `/api/user/profile/roles` | `auth:sanctum,web` | Return user's roles |
| `GET` | `/api/auth/providers` | Public (`10/min`) | List configured OAuth providers |
| `GET` | `/api/auth/{provider}/redirect` | Public (`10/min`) | Start web OAuth redirect (`google`, `facebook`, `apple`) |
| `GET` | `/api/auth/{provider}/callback` | Public (`10/min`) | Handle web OAuth callback |
| `POST` | `/api/auth/oauth/token` | Public (`10/min`) | Exchange provider access token for session |
| `POST` | `/api/auth/unlink-provider` | `auth:sanctum,web` | Unlink OAuth provider |

*(Local-only debug routes `/api/verification-tokens*`, `/api/auth/test-socialite`, and `/api/auth/test-google-config` are routed only when `APP_ENV=local`.)*

---

## Key Request & Response Contracts

### Signup (`POST /api/user/signup`)
**Request:**
```json
{
  "username": "quadir",
  "email": "quadir@example.com",
  "password": "Password1!",
  "phone_number": "+2348012345678"
}
```
- `email` validates `required|email|unique:users,email`.
- Logs user in for a normal session (`Auth::guard('web')->login($user, false)` — **no** 30-day `remember_web_*` cookie before verification).
- Response `data`: `{ user, email_verification_required: true, verification_email_sent: true|false }`.

### Login & 2FA Challenge (`POST /api/user/login` → `POST /api/2fa/challenge`)
- Without 2FA: `data` returns `{ user }` (`UserAccountResource` shape: `{ id, username, email, phone_number, profile_picture, email_verified_at, is_active, two_factor_enabled, roles, permissions }`).
- **Privileged accounts (`superadmin`, `admin`, `staff`):** 2FA is mandatory (auto-enabled on login if missing; disabling via `POST /api/2fa/disable` returns `403`). Deactivated accounts (`is_active: false`) are rejected with `403`.
- With 2FA enabled: `POST /api/user/login` sends a 6-digit email code and returns:
```json
{
  "success": true,
  "data": {
    "requires_2fa": true,
    "user_id": 12,
    "challenge_token": "64-char-token",
    "expires_at": "2026-12-27T04:15:00.000000Z"
  }
}
```
- Submit `POST /api/2fa/challenge` with `{ "challenge_token": "...", "code": "123456" }` (or a 10-char single-use recovery code). On wrong code, `400` includes `data.attempts_remaining`. On success, creates the authenticated session (respecting `remember_me` from the original login call) and returns `{ user }`.

---

## Frontend Integration Notes
1. Always check `data.requires_2fa` on login; if `true`, route to the 2FA screen and keep `data.challenge_token` in component state for `POST /api/2fa/challenge`.
2. Treat `GET /api/user/profile` returning `401` as unauthenticated and handle `422` field errors from `error.data.errors`.
3. Email verification & reset tokens also survive cache restarts via database fallback (`email_verification_tokens`, `password_reset_tokens`).
