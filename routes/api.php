<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Auth;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\UserController;
use App\Http\Controllers\SellerController;
use App\Http\Controllers\CategoryController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\SubcategoryController;
use App\Http\Controllers\AttributeController;
use App\Http\Controllers\AttributeValueController;
use App\Http\Controllers\VariantController;
use App\Http\Controllers\CartController;
use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\OrderController;
use App\Http\Controllers\SellerOrderController;
use App\Http\Controllers\InventoryController;
use App\Http\Controllers\PaymentController;

use App\Http\Controllers\VerificationTokenController;
use App\Http\Controllers\SocialAuthController;
use App\Http\Controllers\NotificationController;
use App\Http\Controllers\RefundController;
use App\Http\Controllers\PayoutController;
use App\Http\Controllers\AdminStaffController;
use App\Http\Controllers\AdminOperationsController;



/*
|--------------------------------------------------------------------------
| API Routes
|--------------------------------------------------------------------------
*/

// Public Routes
Route::middleware(['throttle:6,1'])->prefix('user')->group(function () {
    Route::post('/login', [UserController::class, 'login']);
    Route::post('/signup', [UserController::class, 'register']);

    // Protected routes
    Route::middleware(['auth:sanctum,web'])->group(function () {
        Route::post('/resend-verification-email', [UserController::class, 'resendVerificationEmail']);
        Route::get('/email-verification-status', [UserController::class, 'checkEmailVerification']);
        // Allow users to update their email address (verified or unverified)
        Route::patch('/update-email', [UserController::class, 'updateEmail'])->middleware('throttle:3,60');
    });
});

// Password Reset Routes (Public)
Route::middleware(['throttle:6,1'])->group(function () {
    Route::post('/forgot-password', [UserController::class, 'forgotPassword'])->name('password.email');
    Route::post('/reset-password/token', [UserController::class, 'resetPasswordWithToken'])->name('password.reset.token');
    Route::post('/reset-password/code', [UserController::class, 'resetPasswordWithCode'])->name('password.reset.code');
    Route::post('/verify-reset-token', [UserController::class, 'verifyResetToken'])->name('password.verify.token');
    Route::post('/verify-reset-code', [UserController::class, 'verifyResetCode'])->name('password.verify.code');
});

// OAuth Routes (Public)
Route::middleware(['throttle:10,1'])->prefix('auth')->group(function () {
    // Development-only diagnostics; not routed outside the local environment.
    if (app()->environment('local')) {
        // Test route to verify Socialite is working
        Route::get('/test-socialite', function () {
            try {
                $providers = ['google', 'facebook', 'apple'];
                return response()->json([
                    'success' => true,
                    'message' => 'Socialite is working',
                    'data' => [
                        'socialite_class_exists' => class_exists(\Laravel\Socialite\Facades\Socialite::class),
                        'supported_providers' => $providers
                    ]
                ]);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Socialite error: ' . $e->getMessage()
                ]);
            }
        });

        // Test route to verify Google OAuth configuration
        Route::get('/test-google-config', function () {
            try {
                $config = config('services.google');
                return response()->json([
                    'success' => true,
                    'message' => 'Google OAuth configuration',
                    'data' => [
                        'client_id_set' => !empty($config['client_id']),
                        'client_secret_set' => !empty($config['client_secret']),
                        'redirect_uri' => $config['redirect'],
                        'can_create_driver' => true
                    ]
                ]);
            } catch (\Exception $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Google OAuth config error: ' . $e->getMessage()
                ]);
            }
        });
    }

    // Get supported OAuth providers
    Route::get('/providers', [SocialAuthController::class, 'getSupportedProviders'])->name('oauth.providers');

    // OAuth redirect (for web-based flow)
    Route::get('/{provider}/redirect', [SocialAuthController::class, 'redirectToProvider'])->name('oauth.redirect');

    // OAuth callback (for web-based flow)
    Route::get('/{provider}/callback', [SocialAuthController::class, 'handleProviderCallback'])->name('oauth.callback');

    // OAuth token authentication (for mobile/SPA)
    Route::post('/oauth/token', [SocialAuthController::class, 'authenticateWithToken'])->name('oauth.token');

    // Accept staff invitation (public, token-gated)
    Route::post('/invitations/accept', [AdminStaffController::class, 'acceptInvitation'])
        ->middleware('throttle:6,1')
        ->name('staff.invitations.accept');
});

// OAuth Protected Routes
Route::middleware(['auth:sanctum,web'])->prefix('auth')->group(function () {
    // Unlink OAuth provider
    Route::post('/unlink-provider', [SocialAuthController::class, 'unlinkProvider'])->name('oauth.unlink');
});

// Email Verification Routes (Public)
Route::post('/verify-email/token', [UserController::class, 'verifyEmailToken'])->name('verify.email.token');
Route::get('/verify-email/{token}', [UserController::class, 'verifyEmailToken'])->name('verify.email');
Route::post('/verify-email/code', [UserController::class, 'verifyEmailCode'])->name('verify.email.code');

// Two-Factor Authentication Routes
Route::middleware(['throttle:6,1'])->post('/2fa/challenge', [UserController::class, 'verifyTwoFactorChallenge'])->name('2fa.challenge');
Route::middleware(['auth:sanctum,web'])->prefix('2fa')->group(function () {
    Route::post('/enable', [UserController::class, 'enableTwoFactor'])->name('2fa.enable');
    Route::post('/disable', [UserController::class, 'disableTwoFactor'])->name('2fa.disable');
    Route::post('/verify', [UserController::class, 'verifyTwoFactorCode'])->name('2fa.verify');
    Route::post('/recovery-codes', [UserController::class, 'getRecoveryCodes'])->name('2fa.recovery-codes');
});



// Verification Token Routes (Development Only)
if (app()->environment('local')) {
    Route::prefix('verification-tokens')->group(function () {
        Route::get('/', [VerificationTokenController::class, 'index'])->name('verification-tokens.index');
        Route::get('/{token}', [VerificationTokenController::class, 'show'])->name('verification-tokens.show');
        Route::delete('/{token}', [VerificationTokenController::class, 'destroy'])->name('verification-tokens.destroy');
        Route::delete('/', [VerificationTokenController::class, 'destroyAll'])->name('verification-tokens.destroy-all');
    });
}



// Public Resource Routes (reads)
Route::apiResources([
    'categories' => CategoryController::class,
    'locations' => LocationController::class,
    'subcategories' => SubcategoryController::class,
    'attributes' => AttributeController::class,
    'attributes.values' => AttributeValueController::class,
], ['only' => ['index', 'show']]);

// Catalogue writes require catalogue.manage permission
Route::middleware(['auth:sanctum', 'permission:catalogue.manage'])->group(function () {
    Route::apiResources([
        'categories' => CategoryController::class,
        'locations' => LocationController::class,
        'subcategories' => SubcategoryController::class,
        'attributes' => AttributeController::class,
        'attributes.values' => AttributeValueController::class,
    ], ['except' => ['index', 'show']]);
});

// Additional Public Routes
Route::prefix('attributes')->group(function () {
    Route::get('/subcategory/{subcategoryId}', [AttributeController::class, 'getAttributesForSubcategory']);
    Route::post('/validate/{subcategoryId}', [AttributeController::class, 'validateAttributeCombination']);
});

// Public Checkout Routes
Route::prefix('checkout')->group(function () {
    // Calculate totals (shipping, tax, etc.)
    Route::post('/calculate', [CheckoutController::class, 'calculateTotals'])->middleware('throttle:30,1')->name('checkout.calculate');

    // Get shipping methods
    Route::get('/shipping-methods', [CheckoutController::class, 'getShippingMethods'])->name('checkout.shipping-methods');

    // Get payment methods
    Route::get('/payment-methods', [CheckoutController::class, 'getPaymentMethods'])->name('checkout.payment-methods');
});

// Public Cart Routes
Route::prefix('cart')->group(function () {
    Route::get('/', [CartController::class, 'viewCart'])->name('cart.view');
    Route::post('/items', [CartController::class, 'addToCart'])->name('cart.add');
    Route::put('/items/{id}', [CartController::class, 'updateCartItem'])->name('cart.update');
    Route::delete('/items/{id}', [CartController::class, 'deleteCartItem'])->name('cart.delete');
    Route::delete('/', [CartController::class, 'clearCart'])->name('cart.clear');
});

// Protected Routes - accessible via both session and token auth
Route::middleware(['auth:sanctum,web'])->group(function () {
    // User Auth Routes
    Route::post('/user/logout', [UserController::class, 'logout']);

    // User Profile Routes
    Route::prefix('user/profile')->group(function() {
        Route::get('/', [UserController::class, 'getProfile']);
        Route::put('/', [UserController::class, 'updateProfile']);
        Route::post('/upload-picture', [UserController::class, 'uploadProfilePicture']);
        Route::get('/roles', [UserController::class, 'getRoles']);
    });

    // Image Management Routes (Protected)
    Route::prefix('images')->middleware(['role:seller|admin'])->group(function() {
        Route::delete('/{imageId}', [\App\Http\Controllers\ImageController::class, 'destroy'])->name('images.destroy');
    });

    // Product Management Routes (Protected)
    Route::prefix('products')->group(function () {
        // IMPORTANT: Specific routes must come before wildcard routes
        // Seller routes - require seller role
        Route::middleware(['role:seller|admin'])->group(function() {

            // Step-by-step product management (create AND update)
            Route::post('/basic-info', [ProductController::class, 'createBasicInfo'])->name('products.basic-info.create');
            Route::put('/{product}/basic-info', [ProductController::class, 'updateBasicInfo'])->name('products.basic-info.update');
            Route::post('/{product}/attributes', [ProductController::class, 'addAttributes'])->name('products.attributes');
            Route::post('/{product}/images', [ProductController::class, 'uploadImages'])->name('products.images');
            Route::post('/{product}/publish', [ProductController::class, 'reviewAndPublish'])->name('products.publish');

            // Product management
            Route::delete('/{product}', [ProductController::class, 'destroy'])->name('products.destroy');
            Route::patch('/{product}/status', [ProductController::class, 'updateStatus'])->name('products.update-status');

            // Seller-specific product management
            Route::get('/my-products', [ProductController::class, 'myProducts'])->name('products.my-products');
            Route::get('/my-stats', [ProductController::class, 'myProductStats'])->name('products.my-stats');
            Route::patch('/bulk-status', [ProductController::class, 'bulkUpdateStatus'])->name('products.bulk-status');

            // Protected variant routes
            Route::post('/{productId}/variants', [VariantController::class, 'store'])->name('variants.store');
            Route::put('/variants/{id}', [VariantController::class, 'update'])->name('variants.update');
            Route::delete('/variants/{id}', [VariantController::class, 'destroy'])->name('variants.destroy');
            Route::post('/variants/{id}/images', [VariantController::class, 'uploadImages'])->name('variants.images.upload');
            Route::delete('/variants/{id}/images/{imageId}', [VariantController::class, 'deleteImage'])->name('variants.images.delete');
            Route::post('/variants/batch/update', [VariantController::class, 'batchUpdate'])->name('variants.batch.update');
        });
    });

    // Inventory Management Routes (Protected - Sellers only)
    Route::prefix('inventory')->middleware(['role:seller|admin'])->group(function () {
        // Get inventory summary
        Route::get('/summary', [InventoryController::class, 'getSummary'])->name('inventory.summary');

        // Get out of stock items
        Route::get('/out-of-stock/products', [InventoryController::class, 'getOutOfStockProducts'])->name('inventory.out-of-stock.products');
        Route::get('/out-of-stock/variants', [InventoryController::class, 'getOutOfStockVariants'])->name('inventory.out-of-stock.variants');

        // Stock adjustments
        Route::post('/products/{product}/adjust', [InventoryController::class, 'adjustProductStock'])->name('inventory.products.adjust');
        Route::post('/variants/{variant}/adjust', [InventoryController::class, 'adjustVariantStock'])->name('inventory.variants.adjust');
        Route::post('/bulk-adjust', [InventoryController::class, 'bulkAdjustment'])->name('inventory.bulk-adjust');

        // Stock management settings
        Route::post('/products/{product}/manage-stock', [InventoryController::class, 'setProductStockManagement'])->name('inventory.products.manage-stock');
    });

    // Seller Routes
    Route::prefix('sellers')->group(function () {
        // Seller profile & private KYC document download (owner or kyc.review permission)
        Route::middleware('auth:sanctum')->group(function() {
            Route::get('{seller}', [SellerController::class, 'show'])->name('sellers.show');
            Route::get('{seller}/document', [SellerController::class, 'downloadDocument'])->name('sellers.document.download');
        });

        // Seller Order Management Routes
        Route::prefix('seller/orders')->group(function () {
            // List all orders containing the seller's products
            Route::get('/', [SellerOrderController::class, 'index'])->name('seller.orders.index');

            // View a specific order with items sold by the seller
            Route::get('/{id}', [SellerOrderController::class, 'show'])->name('seller.orders.show');

            // Update the status of the seller's items in an order
            Route::put('/{id}/status', [SellerOrderController::class, 'updateStatus'])->name('seller.orders.update-status');
        });
    });

    // Seller Order Management Alias (/api/seller/orders)
    Route::prefix('seller/orders')->group(function () {
        Route::get('/', [SellerOrderController::class, 'index'])->name('seller-alias.orders.index');
        Route::get('/{id}', [SellerOrderController::class, 'show'])->name('seller-alias.orders.show');
        Route::put('/{id}/status', [SellerOrderController::class, 'updateStatus'])->name('seller-alias.orders.update-status');
    });

    // Seller Earnings & Payouts
    Route::prefix('seller')->middleware(['role:seller|admin'])->group(function () {
        Route::get('/earnings', [PayoutController::class, 'earnings'])->name('seller.earnings.index');
        Route::get('/earnings/summary', [PayoutController::class, 'summary'])->name('seller.earnings.summary');
        Route::get('/payouts', [PayoutController::class, 'index'])->name('seller.payouts.index');
        Route::post('/payouts', [PayoutController::class, 'store'])->name('seller.payouts.store');
    });

    // Notification routes — available to all authenticated users (buyers and sellers)
    Route::prefix('notifications')->group(function () {
        Route::get('/', [NotificationController::class, 'index'])->name('notifications.index');
        Route::get('/unread-count', [NotificationController::class, 'getUnreadCount'])->name('notifications.unread-count');
        Route::post('/{id}/read', [NotificationController::class, 'markAsRead'])->name('notifications.mark-read');
        Route::post('/mark-all-read', [NotificationController::class, 'markAllAsRead'])->name('notifications.mark-all-read');
        Route::delete('/{id}', [NotificationController::class, 'destroy'])->name('notifications.destroy');
        Route::get('/preferences', [NotificationController::class, 'getPreferences'])->name('notifications.preferences.get');
        Route::put('/preferences', [NotificationController::class, 'updatePreferences'])->name('notifications.preferences.update');
    });

    // New Seller Verification Routes - Step by Step Approach
    Route::prefix('seller')->middleware('auth:sanctum')->group(function () {
        Route::post('/onboard', [SellerController::class, 'onboard'])->name('seller.onboard');
        Route::post('/send-phone-otp', [SellerController::class, 'sendPhoneOtp'])->middleware('throttle:sms-otp-send')->name('seller.send-phone-otp');
        Route::post('/verify-phone', [SellerController::class, 'verifyPhone'])->middleware('throttle:sms-otp-verify')->name('seller.verify-phone');
        Route::post('/update-profile', [SellerController::class, 'updateProfile'])->name('seller.update-profile');
        Route::post('/verify-kyc', [SellerController::class, 'verifyKYC'])->name('seller.verify-kyc');
        Route::post('/accept-agreement', [SellerController::class, 'acceptAgreement'])->name('seller.accept-agreement');
        Route::get('/banks', [SellerController::class, 'listBanks'])->name('seller.banks');
        Route::post('/resolve-bank', [SellerController::class, 'resolveBankAccount'])->middleware('throttle:20,1')->name('seller.resolve-bank');
        Route::post('/update-payment-info', [SellerController::class, 'updatePaymentInfo'])->name('seller.update-payment-info');
        Route::post('/update-social-media', [SellerController::class, 'updateSocialMedia'])->name('seller.update-social-media');
        Route::post('/complete-onboarding', [SellerController::class, 'completeOnboarding'])->name('seller.complete-onboarding');
        Route::get('/progress', [SellerController::class, 'getProgress'])->name('seller.progress');
    });

    // Logout route (requires authentication)
    Route::post('/logout', [UserController::class, 'logout'])->name('user.logout');

    // Protected Cart Routes (require authentication)
    Route::prefix('cart')->group(function () {
        // Route to transfer guest cart to user cart after login
        Route::post('/transfer', [CartController::class, 'transferGuestCart'])->name('cart.transfer');
        // Automatic cart transfer after login (no parameters needed)
        Route::get('/transfer-after-login', [CartController::class, 'transferGuestCart'])->name('cart.transfer-after-login');
    });

    // Protected Checkout Routes (require authentication)
    Route::prefix('checkout')->group(function () {
        // Place an order
        Route::post('/place-order', [CheckoutController::class, 'placeOrder'])->middleware('throttle:10,1')->name('checkout.place-order');
    });

    // Protected payment routes
    Route::prefix('payments')->group(function () {
        Route::post('/orders/{orderNumber}/initialize', [PaymentController::class, 'initialize'])
            ->where('orderNumber', 'ORD[A-Z0-9]{14}')
            ->middleware('throttle:10,1')
            ->name('payments.initialize');
        Route::get('/verify', [PaymentController::class, 'verify'])->middleware('throttle:20,1')->name('payments.verify');
    });

    // Protected Order Routes (require authentication)
    Route::prefix('orders')->group(function () {
        // List user's orders
        Route::get('/', [OrderController::class, 'index'])->name('orders.index');

        // View a specific order
        Route::get('/{orderNumber}', [OrderController::class, 'show'])
            ->where('orderNumber', 'ORD[A-Z0-9]{14}')
            ->name('orders.show');

        // Cancel an order
        Route::post('/{orderNumber}/cancel', [OrderController::class, 'cancel'])
            ->where('orderNumber', 'ORD[A-Z0-9]{14}')
            ->middleware('throttle:10,1')
            ->name('orders.cancel');

        // Request a refund for a paid order
        Route::post('/{orderNumber}/refund', [RefundController::class, 'requestRefund'])
            ->where('orderNumber', 'ORD[A-Z0-9]{14}')
            ->middleware('throttle:5,1')
            ->name('orders.refund');

        // Confirm delivery / accept order (releases escrow earnings early)
        Route::post('/{orderNumber}/confirm-delivery', [OrderController::class, 'confirmDelivery'])
            ->where('orderNumber', 'ORD[A-Z0-9]{14}')
            ->middleware('throttle:10,1')
            ->name('orders.confirm-delivery');

        // Open a dispute / conflict on a paid order (holds escrow release)
        Route::post('/{orderNumber}/dispute', [OrderController::class, 'openDispute'])
            ->where('orderNumber', 'ORD[A-Z0-9]{14}')
            ->middleware('throttle:5,1')
            ->name('orders.dispute');
    });
});

// Paystack calls these endpoints without the user's session.
Route::get('/payments/paystack/callback', [PaymentController::class, 'callback'])->name('payments.paystack.callback');
Route::post('/payments/paystack/webhook', [PaymentController::class, 'webhook'])->name('payments.paystack.webhook');

// Public Product Routes
Route::prefix('products')->group(function () {
    // Top products for home page (must come before catch-all routes)
    Route::get('/top', [ProductController::class, 'topProducts'])->name('products.top');
    Route::get('/trending', [ProductController::class, 'trendingProducts'])->name('products.trending');
    Route::get('/featured', [ProductController::class, 'featuredProducts'])->name('products.featured');

    // Unified product listing with comprehensive filtering
    Route::get('/', [ProductController::class, 'index'])->name('products.index');
    // Get product by slug
    Route::get('/slug/{slug}', [ProductController::class, 'showBySlug'])->name('products.show-by-slug');
    // Get product attributes
    Route::get('/{product}/attributes', [ProductController::class, 'getAttributes'])->name('products.get-attributes');

    // Variant routes
    Route::get('/variants/{id}', [VariantController::class, 'show'])->name('variants.show');
    Route::get('/{productId}/variants', [VariantController::class, 'index'])->name('variants.index');

    // Get product by ID / catch-all route
    Route::get('/{product}', [ProductController::class, 'show'])->name('products.show');
});

// Review system
Route::get('/products/{product}/reviews', [\App\Http\Controllers\ReviewController::class, 'index']);
Route::middleware('auth:sanctum')->group(function () {
    Route::post('/products/{product}/reviews', [\App\Http\Controllers\ReviewController::class, 'store']);
    Route::patch('/reviews/{id}', [\App\Http\Controllers\ReviewController::class, 'update']);
    Route::delete('/reviews/{id}', [\App\Http\Controllers\ReviewController::class, 'destroy']);
    Route::post('/reviews/{id}/reply', [\App\Http\Controllers\ReviewController::class, 'reply']);
    Route::post('/reviews/{id}/flag', [\App\Http\Controllers\ReviewController::class, 'flag']);
    Route::post('/reviews/{id}/helpful', [\App\Http\Controllers\ReviewController::class, 'helpful']);
});



// Product discount management
Route::middleware('auth:sanctum')->group(function () {
    Route::put('products/{product}/discount', [\App\Http\Controllers\ProductController::class, 'updateDiscount']);
    Route::delete('products/{product}/discount', [\App\Http\Controllers\ProductController::class, 'removeDiscount']);
});



// RESTful slug-based fetch routes
Route::get('/categories/slug/{slug}', [CategoryController::class, 'showBySlug']);
Route::get('/subcategories/slug/{slug}', [SubcategoryController::class, 'showBySlug']);
Route::get('/locations/slug/{slug}', [LocationController::class, 'showBySlug']);
Route::get('/attributes/slug/{slug}', [AttributeController::class, 'showBySlug']);
Route::get('/attributes/{attribute}/values/slug/{slug}', [AttributeValueController::class, 'showBySlug']);
// Subcategory filter by category/location slug (location parameter is deprecated)
Route::get('/subcategories/filter', [SubcategoryController::class, 'filterByCategoryAndLocation']);

// Admin & Staff Permission-Gated Routes
Route::middleware(['auth:sanctum'])->group(function () {
    Route::post('/attributes/subcategory/{subcategoryId}/attach', [AttributeController::class, 'attachToSubcategory'])
        ->middleware('permission:catalogue.manage')
        ->name('attributes.subcategory.attach');

    // Staff access management & permissions
    Route::prefix('admin')->middleware('permission:users.manage')->group(function () {
        Route::get('/permissions', [AdminStaffController::class, 'listPermissions'])->name('admin.permissions.index');
        Route::get('/staff', [AdminStaffController::class, 'index'])->name('admin.staff.index');
        Route::post('/staff/invitations', [AdminStaffController::class, 'invite'])->name('admin.staff.invite');
        Route::delete('/staff/invitations/{invitation}', [AdminStaffController::class, 'revokeInvitation'])->name('admin.staff.invitations.revoke');
        Route::patch('/staff/{user}/access', [AdminStaffController::class, 'updateAccess'])->name('admin.staff.access.update');
        Route::post('/staff/{user}/deactivate', [AdminStaffController::class, 'deactivate'])->name('admin.staff.deactivate');
        Route::post('/staff/{user}/reactivate', [AdminStaffController::class, 'reactivate'])->name('admin.staff.reactivate');
    });

    // Audit logs
    Route::get('/admin/audit-logs', [AdminStaffController::class, 'auditLogs'])
        ->middleware('permission:audit.view')
        ->name('admin.audit-logs.index');

    // Dashboard metrics (any privileged permission)
    Route::get('/admin/dashboard', [AdminOperationsController::class, 'dashboard'])
        ->middleware('permission:users.manage|catalogue.manage|products.moderate|orders.view|kyc.review|refunds.review|payouts.manage|reviews.moderate|conflicts.resolve|audit.view')
        ->name('admin.dashboard');

    // Global orders
    Route::prefix('admin/orders')->middleware('permission:orders.view')->group(function () {
        Route::get('/', [AdminOperationsController::class, 'orders'])->name('admin.orders.index');
        Route::get('/{orderNumber}', [AdminOperationsController::class, 'showOrder'])
            ->where('orderNumber', 'ORD[A-Z0-9]{14}')
            ->name('admin.orders.show');
    });

    // Platform products moderation
    Route::prefix('admin/products')->middleware('permission:products.moderate')->group(function () {
        Route::get('/', [AdminOperationsController::class, 'products'])->name('admin.products.index');
        Route::post('/{product}/moderate', [AdminOperationsController::class, 'moderateProduct'])->name('admin.products.moderate');
    });

    // Disputes / conflicts resolution
    Route::prefix('admin/disputes')->middleware('permission:conflicts.resolve')->group(function () {
        Route::get('/', [AdminOperationsController::class, 'disputes'])->name('admin.disputes.index');
        Route::post('/{dispute}/resolve', [AdminOperationsController::class, 'resolveDispute'])->name('admin.disputes.resolve');
    });

    // Review listing & moderation
    Route::prefix('admin/reviews')->middleware('permission:reviews.moderate')->group(function () {
        Route::get('/', [AdminOperationsController::class, 'reviews'])->name('admin.reviews.index');
        Route::post('/{id}/moderate', [\App\Http\Controllers\ReviewController::class, 'moderate'])->name('admin.reviews.moderate');
    });

    // KYC review
    Route::prefix('admin/kyc')->middleware('permission:kyc.review')->group(function () {
        Route::get('/pending', [SellerController::class, 'kycPending'])->name('admin.kyc.pending');
        Route::post('/{seller}/approve', [SellerController::class, 'kycApprove'])->name('admin.kyc.approve');
        Route::post('/{seller}/reject', [SellerController::class, 'kycReject'])->name('admin.kyc.reject');
    });

    // Refund review
    Route::prefix('admin/refunds')->middleware('permission:refunds.review')->group(function () {
        Route::get('/pending', [RefundController::class, 'pending'])->name('admin.refunds.pending');
        Route::post('/{refund}/approve', [RefundController::class, 'approve'])->name('admin.refunds.approve');
        Route::post('/{refund}/reject', [RefundController::class, 'reject'])->name('admin.refunds.reject');
    });

    // Payout processing
    Route::prefix('admin/payouts')->middleware('permission:payouts.manage')->group(function () {
        Route::get('/pending', [PayoutController::class, 'pending'])->name('admin.payouts.pending');
        Route::post('/{payout}/process', [PayoutController::class, 'process'])->name('admin.payouts.process');
        Route::post('/{payout}/complete', [PayoutController::class, 'complete'])->name('admin.payouts.complete');
        Route::post('/{payout}/fail', [PayoutController::class, 'fail'])->name('admin.payouts.fail');
    });
});

// ===== CONVENIENCE BROWSE ROUTES =====
// Category-first browse: GET /categories/{id}/products?subcategory_id=&location_id=&...
Route::get('/categories/{categoryId}/products', function (\Illuminate\Http\Request $request, $categoryId) {
    $request->merge(['category_id' => $categoryId]);
    return app(\App\Http\Controllers\ProductController::class)->index($request);
})->name('categories.products');

// Room-first browse: GET /locations/{id}/products?category_id=&subcategory_id=&...
Route::get('/locations/{locationId}/products', function (\Illuminate\Http\Request $request, $locationId) {
    $request->merge(['location_id' => $locationId]);
    return app(\App\Http\Controllers\ProductController::class)->index($request);
})->name('locations.products');

// Categories active in a room (for grouped room pages)
// GET /locations/{id}/categories → [{ id, name, slug, image_path, product_count }]
Route::get('/locations/{locationId}/categories', [LocationController::class, 'categoriesForLocation'])
     ->name('locations.categories');
