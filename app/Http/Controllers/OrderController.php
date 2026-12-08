<?php

namespace App\Http\Controllers;

use App\Http\Controllers\ImprovedController;
use App\Http\Resources\OrderResource;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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


}
