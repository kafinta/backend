# P0 Security Brief — Backend

This is a focused work order derived from the cross-repo audit
(`FEATURE-AUDIT.md`, findings cited below). It covers **only the P0 security
items**. Everything else is in `BACKEND-CONTRACT-GAPS.md` and is deliberately
out of scope here.

## Ground rules

- One commit per finding, conventional commit messages, no attribution lines.
- Do not refactor unrelated code, rename things, or reformat files.
- There is **no test suite** (`phpunit.xml` exists, `tests/` is empty). Verify
  each change with `php artisan route:list` and a `curl` request.
- Run `php artisan route:list` after route changes and paste the relevant rows
  into the commit body or PR description.
- If a change needs a data migration, write it reversible and test `down()`.
- Keep each change small enough to review in one sitting.

## Suggested branch

```
git checkout -b security/p0-hardening
```

## 1. CAT-01 — catalogue write endpoints are unauthenticated (critical)

**Where:** `routes/api.php:145-151`

```php
Route::apiResources([
    'categories' => CategoryController::class,
    'locations' => LocationController::class,
    'subcategories' => SubcategoryController::class,
    'attributes' => AttributeController::class,
    'attributes.values' => AttributeValueController::class,
]);
```

This block sits outside every middleware group, and the five controllers perform
no authorization in `store`, `update`, or `destroy` (e.g.
`app/Http/Controllers/CategoryController.php:46-127`,
`app/Http/Controllers/LocationController.php:32-113`). Anonymous requests can
create, rename, and delete catalogue rows, including unlinking image files.

**Change:** restrict the public resource routes to reads, and put the write verbs
behind authentication plus an admin role. The `role` middleware alias already
exists (`app/Http/Kernel.php:66`) and is used elsewhere as `role:seller|admin`.

```php
Route::apiResources([
    // ...
], ['only' => ['index', 'show']]);

Route::middleware(['auth:sanctum', 'role:admin'])->group(function () {
    Route::apiResources([
        // same five resources
    ], ['except' => ['index', 'show']]);
});
```

**Acceptance:** `php artisan route:list --path=api/categories` shows write verbs
behind `auth:sanctum` and `role:admin`; an unauthenticated
`curl -X DELETE /api/categories/1` returns 401/403, not 200.

## 2. CAT-02 — attribute schema rewritable by any signed-in user (high)

**Where:** `routes/api.php:406-409` and
`app/Http/Controllers/AttributeController.php:145-180`

`POST /attributes/subcategory/{id}/attach` requires only `auth:sanctum`, so any
buyer account can change which attributes are required or filterable for any
subcategory.

**Change:** add `role:admin` to the group.

**Acceptance:** a customer token receives 403; an admin token still succeeds.

## 3. ONB-03 — KYC documents are publicly reachable (high)

**Where:** `app/Services/FileService.php:43` (uploads always use the `public`
disk), `app/Http/Controllers/SellerController.php:228-231` (KYC upload) and
`:579-623` (`downloadDocument`, which checks ownership but protects nothing
because the file is served directly from `/storage/...`).

**Change:** store seller identity documents on the private `local` disk
(`config/filesystems.php:33-36`, root `storage/app`) and serve them only through
`downloadDocument`.

Expected shape:

1. `FileService::uploadFile()` takes an optional disk argument, defaulting to
   `public` so product and category images keep working.
2. `verifyKYC` uploads to `local` and stores a path **without** the `/storage/`
   prefix (or records the disk explicitly).
3. `downloadDocument` reads from the same disk, still enforcing owner-or-admin.
4. A one-off migration or artisan command moves any existing
   `storage/app/public/seller-documents/*` files to the private disk and rewrites
   `sellers.id_document`.

**Acceptance:** the owner can download their document; another seller receives
403; a direct `GET /storage/seller-documents/<file>` now returns 404.

**Careful:** this is the only item with a data migration. Keep it in its own
commit and test the rollback.

## 4. A-05 — debug and token routes are publicly routable (high)

**Where:** `routes/api.php:59-98` (`GET /auth/test-socialite`,
`GET /auth/test-google-config`) and `:135-140` (`verification-tokens` index,
show, destroy, destroy-all).

`verification-tokens` lists and deletes email-verification tokens; the two test
routes report OAuth configuration state.

**Change:** remove them, or wrap them in
`if (app()->environment('local')) { ... }`. The token routes are labelled
"Development Only" in a comment but are not gated.

**Acceptance:** with `APP_ENV=production`, none of these routes appear in
`php artisan route:list`.

## 5. ONB-05 — KYC payload is written to the application log (medium)

**Where:** `app/Http/Controllers/SellerController.php:150-160`

The controller logs `$request->all()` and file metadata for every KYC
submission, including `id_number`.

**Change:** remove the debug logging, or reduce it to non-sensitive fields (no
id number, no file contents). Delete the neighbouring debug blocks at `:162-174`
and `:186-192` while you are there — they were added to diagnose a multipart
handler issue.

**Acceptance:** submitting KYC writes no identity data to `storage/logs`.

## 6. REV-04 — deleting a review cannot succeed (medium)

**Where:** `app/Http/Controllers/ReviewController.php:87-96`

`destroy()` calls `$this->authorize('delete', $review)`, but the project has no
`app/Policies` directory and no `ReviewPolicy`, so the ability is undefined and
the request is denied for everyone.

**Change:** either add `app/Policies/ReviewPolicy.php` (Laravel discovers
`{Model}Policy` automatically) with owner-or-admin rules, or use the same
ownership check as `update()` at `:67-68` and allow admins. Whichever you pick,
make `update` and `destroy` consistent.

Also remove the unused `Gate` import at `:10` if the policy route makes it dead.

**Acceptance:** a review's author can delete it; another user receives 403; an
admin can delete any review.

## Out of scope

Do not start these here: variant support in `ProductResource` (`INV-03`),
earnings/payout API (`SD-01`), cart availability validation (`CRT-01/02`),
publish-time required attributes (`PRD-02`), order pagination (`ORD-04`),
notification route shape (`NOTIF-02`). They are in `BACKEND-CONTRACT-GAPS.md`
with priorities.

## Finish

```bash
php artisan route:list > /tmp/routes-after.txt
git log --oneline main..HEAD      # six commits, one per finding
```

Open a PR against the backend's default branch describing each finding and the
verification performed. The frontend never calls the write, debug, or token
routes that are being gated, so this branch can merge independently of the
frontend branch.
