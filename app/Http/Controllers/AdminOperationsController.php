<?php

namespace App\Http\Controllers;

use App\Http\Resources\OrderResource;
use App\Http\Resources\ProductResource;
use App\Http\Resources\ReviewResource;
use App\Models\AdminAuditLog;
use App\Models\Dispute;
use App\Models\Order;
use App\Models\Product;
use App\Models\Payout;
use App\Models\Refund;
use App\Models\Review;
use App\Models\Seller;
use App\Models\User;
use App\Services\PayoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AdminOperationsController extends ImprovedController
{
    public function __construct(private PayoutService $payoutService)
    {
    }

    /**
     * Consolidated admin dashboard metrics.
     * GET /api/admin/dashboard
     */
    public function dashboard()
    {
        $metrics = [
            'pending_kyc' => Seller::where('kyc_status', 'pending')->count(),
            'pending_refunds' => Refund::where('status', 'pending')->count(),
            'pending_payouts' => Payout::whereIn('status', ['pending', 'processing'])->count(),
            'open_disputes' => Dispute::whereIn('status', ['open', 'under_review'])->count(),
            'flagged_reviews' => Review::where('status', 'flagged')
                ->orWhere(function ($q) {
                    $q->where('status', 'active')->whereNotNull('flagged_by');
                })
                ->count(),
            'total_products' => Product::count(),
            'draft_products' => Product::where('status', 'draft')->count(),
            'total_orders' => Order::count(),
            'paid_orders' => Order::whereNotNull('paid_at')->count(),
            'gross_revenue' => round((float) Order::whereNotNull('paid_at')->where('status', '!=', 'cancelled')->sum('total'), 2),
            'active_sellers' => Seller::where('kyc_status', 'approved')->count(),
            'total_customers' => User::whereHas('roles', fn ($q) => $q->where('slug', 'customer'))->count(),
        ];

        return $this->respondWithSuccess('Dashboard metrics retrieved', 200, $metrics);
    }

    /**
     * Global paginated order search & filtering.
     * GET /api/admin/orders
     */
    public function orders(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));
        $query = Order::query()
            ->with(['user:id,username,email', 'orderItems.product:id,name', 'payment'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            if (!in_array($status, ['pending', 'processing', 'shipped', 'delivered', 'cancelled'], true)) {
                return $this->respondWithError('Invalid order status filter.', 422);
            }
            $query->where('status', $status);
        }

        if ($request->has('paid')) {
            $request->boolean('paid') ? $query->whereNotNull('paid_at') : $query->whereNull('paid_at');
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('order_number', 'like', "%{$search}%")
                    ->orWhere('shipping_name', 'like', "%{$search}%")
                    ->orWhereHas('user', fn ($uq) => $uq->where('email', 'like', "%{$search}%")->orWhere('username', 'like', "%{$search}%"));
            });
        }

        $orders = $query->paginate($perPage);

        return $this->respondWithSuccess('Orders retrieved successfully', 200, [
            'orders' => OrderResource::collection($orders->items()),
            'pagination' => [
                'current_page' => $orders->currentPage(),
                'last_page' => $orders->lastPage(),
                'per_page' => $orders->perPage(),
                'total' => $orders->total(),
                'has_more_pages' => $orders->hasMorePages(),
            ],
        ]);
    }

    /**
     * Detailed global order lookup by order number.
     * GET /api/admin/orders/{orderNumber}
     */
    public function showOrder(string $orderNumber)
    {
        $order = Order::with(['user', 'orderItems.product', 'orderItems.variant', 'payment', 'refunds', 'disputes'])
            ->where('order_number', strtoupper($orderNumber))
            ->first();

        if (!$order) {
            return $this->respondWithError('Order not found', 404);
        }

        return $this->respondWithSuccess('Order retrieved successfully', 200, [
            'order' => new OrderResource($order),
            'refunds' => $order->refunds,
            'disputes' => $order->disputes,
            'buyer_confirmed_at' => $order->buyer_confirmed_at,
        ]);
    }

    /**
     * Paginated review moderation queue.
     * GET /api/admin/reviews
     */
    public function reviews(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));
        $query = Review::query()
            ->whereNull('parent_review_id')
            ->with(['user:id,username', 'replies.user:id,username', 'helpfulVotes'])
            ->orderBy('created_at', 'desc');

        if ($request->boolean('flagged_only')) {
            $query->where(function ($q) {
                $q->where('status', 'flagged')->orWhereNotNull('flagged_by');
            });
        } elseif ($request->filled('status')) {
            $status = (string) $request->input('status');
            if (!in_array($status, ['active', 'flagged', 'removed'], true)) {
                return $this->respondWithError('Invalid review status filter.', 422);
            }
            $query->where('status', $status);
        }

        $reviews = $query->paginate($perPage);

        return $this->respondWithSuccess('Reviews retrieved successfully', 200, [
            'reviews' => ReviewResource::collection($reviews->items()),
            'pagination' => [
                'current_page' => $reviews->currentPage(),
                'last_page' => $reviews->lastPage(),
                'per_page' => $reviews->perPage(),
                'total' => $reviews->total(),
                'has_more_pages' => $reviews->hasMorePages(),
            ],
        ]);
    }

    /**
     * Platform-wide paginated product listing for moderation.
     * GET /api/admin/products
     */
    public function products(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));
        $query = Product::query()
            ->with(['user.seller:id,user_id,business_name', 'category', 'subcategory', 'images'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            if (!in_array($status, ['draft', 'active', 'paused', 'denied', 'out_of_stock'], true)) {
                return $this->respondWithError('Invalid product status filter.', 422);
            }
            $query->where('status', $status);
        }

        if ($request->has('is_featured')) {
            $query->where('is_featured', $request->boolean('is_featured'));
        }

        if ($request->filled('search')) {
            $search = trim((string) $request->input('search'));
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%");
            });
        }

        $products = $query->paginate($perPage);

        return $this->respondWithSuccess('Products retrieved successfully', 200, [
            'products' => ProductResource::collection($products->items()),
            'pagination' => [
                'current_page' => $products->currentPage(),
                'last_page' => $products->lastPage(),
                'per_page' => $products->perPage(),
                'total' => $products->total(),
                'has_more_pages' => $products->hasMorePages(),
            ],
        ]);
    }

    /**
     * Moderate a platform product (approve/activate, pause, deny, or toggle featured).
     * POST /api/admin/products/{product}/moderate
     */
    public function moderateProduct(Request $request, Product $product)
    {
        $validator = Validator::make($request->all(), [
            'status' => 'sometimes|in:active,paused,denied',
            'denial_reason' => 'required_if:status,denied|nullable|string|max:1000',
            'is_featured' => 'sometimes|boolean',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        $updates = [];
        if ($request->filled('status')) {
            $updates['status'] = $request->input('status');
            $updates['denial_reason'] = $request->input('status') === 'denied'
                ? $request->input('denial_reason')
                : null;
        }
        if ($request->has('is_featured')) {
            $updates['is_featured'] = $request->boolean('is_featured');
        }

        if (empty($updates)) {
            return $this->respondWithError('Provide status or is_featured to update.', 422);
        }

        $product->update($updates);

        AdminAuditLog::record(
            action: 'product.moderated',
            actorId: auth()->id(),
            targetType: Product::class,
            targetId: $product->id,
            outcome: 'success',
            metadata: $updates,
            ipAddress: $request->ip()
        );

        return $this->respondWithSuccess('Product moderated successfully', 200, [
            'product' => new ProductResource($product->fresh(['user.seller', 'category', 'subcategory', 'images'])),
        ]);
    }

    /**
     * Paginated buyer/seller conflict & dispute queue.
     * GET /api/admin/disputes
     */
    public function disputes(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));
        $query = Dispute::query()
            ->with(['order:id,order_number,status,total,currency,paid_at', 'user:id,username,email', 'seller:id,business_name', 'resolver:id,username'])
            ->orderBy('created_at', 'desc');

        if ($request->filled('status')) {
            $status = (string) $request->input('status');
            if (!in_array($status, ['open', 'under_review', 'resolved_release', 'resolved_refund', 'closed'], true)) {
                return $this->respondWithError('Invalid dispute status filter.', 422);
            }
            $query->where('status', $status);
        }

        $disputes = $query->paginate($perPage);

        return $this->respondWithSuccess('Disputes retrieved successfully', 200, [
            'disputes' => $disputes->items(),
            'pagination' => [
                'current_page' => $disputes->currentPage(),
                'last_page' => $disputes->lastPage(),
                'per_page' => $disputes->perPage(),
                'total' => $disputes->total(),
                'has_more_pages' => $disputes->hasMorePages(),
            ],
        ]);
    }

    /**
     * Resolve an open dispute (release escrow to seller, mark refunded, or close).
     * POST /api/admin/disputes/{dispute}/resolve
     */
    public function resolveDispute(Request $request, Dispute $dispute)
    {
        $validator = Validator::make($request->all(), [
            'resolution' => 'required|in:resolved_release,resolved_refund,closed',
            'resolution_note' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        if (!$dispute->isOpen()) {
            return $this->respondWithError("Dispute is already '{$dispute->status}'.", 422);
        }

        $resolution = $request->input('resolution');
        $dispute->update([
            'status' => $resolution,
            'resolution_note' => $request->input('resolution_note'),
            'resolved_by' => auth()->id(),
            'resolved_at' => now(),
        ]);

        $order = $dispute->order;
        $earningsReleased = 0;
        $earningsVoided = 0;

        if ($order) {
            if ($resolution === 'resolved_release') {
                $earningsReleased = $this->payoutService->releaseOrderEarnings($order);
            } elseif ($resolution === 'resolved_refund') {
                $earningsVoided = $this->payoutService->voidOrderEarnings($order);
            }
        }

        AdminAuditLog::record(
            action: 'dispute.resolved',
            actorId: auth()->id(),
            targetType: Dispute::class,
            targetId: $dispute->id,
            outcome: 'success',
            metadata: [
                'order_id' => $dispute->order_id,
                'resolution' => $resolution,
                'earnings_released' => $earningsReleased,
                'earnings_voided' => $earningsVoided,
            ],
            ipAddress: $request->ip()
        );

        return $this->respondWithSuccess('Dispute resolved successfully', 200, [
            'dispute' => $dispute->fresh(['order:id,order_number,status', 'resolver:id,username']),
            'earnings_released' => $earningsReleased,
            'earnings_voided' => $earningsVoided,
        ]);
    }
}
