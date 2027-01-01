<?php

namespace App\Http\Controllers;

use App\Http\Controllers\ImprovedController;
use App\Http\Resources\OrderResource;
use App\Models\Dispute;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\PayoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Database\Eloquent\ModelNotFoundException;

class OrderController extends ImprovedController
{
    protected $orderService;

    /**
     * Create a new controller instance.
     *
     * @param OrderService $orderService
     */
    public function __construct(OrderService $orderService)
    {
        $this->orderService = $orderService;
    }

    /**
     * Display a listing of the user's orders.
     *
     * @return \Illuminate\Http\JsonResponse
     */
    public function index(Request $request)
    {
        try {
            $perPage = max(1, min((int) $request->input('per_page', 15), 100));
            $status = $request->input('status');
            if ($status !== null && !in_array($status, ['pending', 'processing', 'shipped', 'delivered', 'cancelled'], true)) {
                return $this->respondWithError('Invalid order status filter.', 422);
            }

            $orders = $this->orderService->getUserOrders($perPage, $status);
            $orders->load(['orderItems.product', 'orderItems.variant', 'payment']);

            return $this->respondWithSuccess('Orders retrieved successfully', 200, [
                'orders' => OrderResource::collection($orders->items()),
                'pagination' => [
                    'current_page'   => $orders->currentPage(),
                    'last_page'      => $orders->lastPage(),
                    'per_page'       => $orders->perPage(),
                    'total'          => $orders->total(),
                    'has_more_pages' => $orders->hasMorePages(),
                ],
            ]);
        } catch (\Exception $e) {
            return $this->respondWithError('Error retrieving orders: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Display the specified order.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function show(string $orderNumber)
    {
        try {
            $order = $this->orderService->getUserOrderByNumber($orderNumber, Auth::id());

            // Load relationships for resource
            $order->load(['orderItems.product', 'orderItems.variant', 'payment']);

            // Add computed fields
            $order->item_count = $order->orderItems->count();
            $order->total_quantity = $order->orderItems->sum('quantity');
            $order->can_cancel = $order->status === 'pending';

            return $this->respondWithSuccess('Order retrieved successfully', 200, new OrderResource($order));
        } catch (ModelNotFoundException $e) {
            return $this->respondWithError('Order not found', 404);
        } catch (\Exception $e) {
            return $this->respondWithError('Error retrieving order: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Cancel the specified order.
     *
     * @param int $id
     * @return \Illuminate\Http\JsonResponse
     */
    public function cancel(string $orderNumber)
    {
        try {
            $order = $this->orderService->getUserOrderByNumber($orderNumber, Auth::id());

            // Check if the order can be cancelled
            if ($order->status !== 'pending') {
                return $this->respondWithError('Only pending orders can be cancelled', 400);
            }

            $order = $this->orderService->cancelUserOrderByNumber($orderNumber, Auth::id());

            // Load relationships for resource
            $order->load(['orderItems.product', 'orderItems.variant', 'payment']);

            // Add computed fields
            $order->item_count = $order->orderItems->count();
            $order->total_quantity = $order->orderItems->sum('quantity');
            $order->can_cancel = false; // Just cancelled

            return $this->respondWithSuccess('Order cancelled successfully', 200, new OrderResource($order));
        } catch (ModelNotFoundException $e) {
            return $this->respondWithError('Order not found', 404);
        } catch (\Exception $e) {
            if (in_array($e->getMessage(), [
                'Only pending orders can be cancelled',
                'Paid orders cannot be cancelled until refunds are supported',
            ], true)) {
                return $this->respondWithError($e->getMessage(), 409);
            }

            return $this->respondWithError('Error cancelling order: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Buyer confirms delivery / accepts order, immediately releasing escrow earnings
     * if no open refund or dispute exists.
     * POST /api/orders/{orderNumber}/confirm-delivery
     */
    public function confirmDelivery(string $orderNumber, PayoutService $payoutService)
    {
        try {
            $order = $this->orderService->getUserOrderByNumber($orderNumber, Auth::id());

            if (!$order->isPaid()) {
                return $this->respondWithError('Only paid orders can be confirmed.', 422);
            }

            if (!in_array($order->status, ['shipped', 'delivered'], true)) {
                return $this->respondWithError('Only shipped or delivered orders can be confirmed.', 422);
            }

            if ($order->hasOpenRefundOrDispute()) {
                return $this->respondWithError('Cannot confirm delivery while a refund or dispute is open.', 422);
            }

            $order->forceFill([
                'status' => 'delivered',
                'delivered_at' => $order->delivered_at ?: now(),
                'buyer_confirmed_at' => $order->buyer_confirmed_at ?: now(),
            ])->save();

            foreach ($order->orderItems as $item) {
                if ($item->status !== 'cancelled') {
                    if ($item->status !== 'delivered') {
                        $item->update(['status' => 'delivered']);
                    }
                    $payoutService->recordOrderItemEarning($item);
                }
            }

            $released = $payoutService->releaseOrderEarnings($order);

            return $this->respondWithSuccess('Delivery confirmed successfully', 200, [
                'order' => new OrderResource($order->fresh(['orderItems.product', 'orderItems.variant', 'payment'])),
                'buyer_confirmed_at' => $order->buyer_confirmed_at,
                'earnings_released' => $released,
            ]);
        } catch (ModelNotFoundException $e) {
            return $this->respondWithError('Order not found', 404);
        } catch (\Throwable $e) {
            return $this->respondWithError('Error confirming delivery: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Buyer opens a dispute/conflict on a paid order (holds escrow release).
     * POST /api/orders/{orderNumber}/dispute
     */
    public function openDispute(Request $request, string $orderNumber)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->respondWithValidationError($validator->errors(), 422);
        }

        try {
            $order = $this->orderService->getUserOrderByNumber($orderNumber, Auth::id());

            if (!$order->isPaid()) {
                return $this->respondWithError('Disputes can only be opened on paid orders.', 422);
            }

            if ($order->disputes()->whereIn('status', ['open', 'under_review'])->exists()) {
                return $this->respondWithError('An open dispute already exists for this order.', 409);
            }

            $firstItem = $order->orderItems()->with('product.user.seller')->first();
            $sellerId = $firstItem?->product?->user?->seller?->id;

            $dispute = Dispute::create([
                'order_id' => $order->id,
                'user_id' => Auth::id(),
                'seller_id' => $sellerId,
                'reason' => $request->input('reason'),
                'status' => 'open',
            ]);

            return $this->respondWithSuccess('Dispute opened successfully', 201, $dispute);
        } catch (ModelNotFoundException $e) {
            return $this->respondWithError('Order not found', 404);
        } catch (\Throwable $e) {
            return $this->respondWithError('Error opening dispute: ' . $e->getMessage(), 500);
        }
    }
}
