<?php

namespace App\Http\Controllers;

use App\Models\Order;
use App\Models\Refund;
use App\Services\RefundService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class RefundController extends ImprovedController
{
    public function __construct(private RefundService $refundService)
    {
    }

    /**
     * Buyer requests a refund for a paid order.
     * POST /api/orders/{orderNumber}/refund
     */
    public function requestRefund(Request $request, string $orderNumber)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $order = Order::where('user_id', Auth::id())
            ->where('order_number', strtoupper($orderNumber))
            ->first();

        if (!$order) {
            return $this->respondWithError('Order not found', 404);
        }

        try {
            $refund = $this->refundService->requestRefund($order, Auth::user(), $request->input('reason'));

            return $this->respondWithSuccess('Refund request submitted successfully', 201, $refund);
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return $this->respondWithError('Error submitting refund request: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Admin lists pending refund requests.
     * GET /api/admin/refunds/pending
     */
    public function pending(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));

        $refunds = Refund::where('status', 'pending')
            ->with(['order:id,order_number,total,currency,paid_at,status', 'user:id,username,email'])
            ->orderBy('created_at', 'asc')
            ->paginate($perPage);

        return $this->respondWithSuccess('Pending refund requests retrieved', 200, [
            'refunds' => $refunds->items(),
            'pagination' => [
                'current_page' => $refunds->currentPage(),
                'last_page' => $refunds->lastPage(),
                'per_page' => $refunds->perPage(),
                'total' => $refunds->total(),
                'has_more_pages' => $refunds->hasMorePages(),
            ],
        ]);
    }

    /**
     * Admin approves a pending refund and triggers Paystack refund.
     * POST /api/admin/refunds/{refund}/approve
     */
    public function approve(Request $request, Refund $refund)
    {
        $validator = Validator::make($request->all(), [
            'note' => 'nullable|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        try {
            $processed = $this->refundService->approveRefund($refund, Auth::id(), $request->input('note'));

            return $this->respondWithSuccess('Refund approved and processed successfully', 200, $processed);
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return $this->respondWithError($e->getMessage(), 502);
        }
    }

    /**
     * Admin rejects a pending refund.
     * POST /api/admin/refunds/{refund}/reject
     */
    public function reject(Request $request, Refund $refund)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        try {
            $rejected = $this->refundService->rejectRefund($refund, Auth::id(), $request->input('reason'));

            return $this->respondWithSuccess('Refund request rejected', 200, $rejected);
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return $this->respondWithError('Error rejecting refund: ' . $e->getMessage(), 500);
        }
    }
}
