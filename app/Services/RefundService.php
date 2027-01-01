<?php

namespace App\Services;

use App\Events\OrderStatusChanged;
use App\Models\Order;
use App\Models\Product;
use App\Models\Refund;
use App\Models\User;
use App\Models\Variant;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use RuntimeException;

class RefundService
{
    public function __construct(private PaystackPaymentService $paymentService)
    {
    }

    public function requestRefund(Order $order, User $user, string $reason): Refund
    {
        if ($order->user_id !== $user->id) {
            throw new InvalidArgumentException('Order does not belong to this user.');
        }

        if (!$order->paid_at) {
            throw new InvalidArgumentException('Only paid orders can be refunded.');
        }

        if ($order->status === 'cancelled') {
            throw new InvalidArgumentException('Cancelled orders cannot be refunded.');
        }

        $windowHours = (int) config('checkout.refund_window_hours', 24);
        if ($windowHours > 0 && $order->paid_at->copy()->addHours($windowHours)->isPast()) {
            throw new InvalidArgumentException("Refund requests must be submitted within {$windowHours} hours of payment.");
        }

        $existing = Refund::where('order_id', $order->id)
            ->whereIn('status', ['pending', 'processed'])
            ->exists();

        if ($existing) {
            throw new InvalidArgumentException('A refund request already exists for this order.');
        }

        return Refund::create([
            'order_id' => $order->id,
            'user_id' => $user->id,
            'amount' => $order->total,
            'reason' => $reason,
            'status' => 'pending',
        ]);
    }

    public function approveRefund(Refund $refund, int $adminId, ?string $adminNote = null): Refund
    {
        if ($refund->status !== 'pending') {
            throw new InvalidArgumentException("Cannot approve refund in '{$refund->status}' status.");
        }

        $order = $refund->order()->with(['payment', 'orderItems'])->firstOrFail();
        $payment = $order->payment;

        if (!$payment || $payment->status !== 'success') {
            throw new InvalidArgumentException('No successful Paystack payment found for this order.');
        }

        $amountMinor = (int) round(((float) $refund->amount) * 100);

        try {
            $gatewayData = $this->paymentService->refund($payment->reference, $amountMinor, $refund->reason);
        } catch (\Throwable $e) {
            $refund->update([
                'status' => 'failed',
                'admin_note' => $e->getMessage(),
                'processed_by' => $adminId,
                'processed_at' => now(),
            ]);
            throw new RuntimeException($e->getMessage(), 0, $e);
        }

        return DB::transaction(function () use ($refund, $order, $adminId, $adminNote, $gatewayData) {
            $lockedRefund = Refund::whereKey($refund->id)->lockForUpdate()->firstOrFail();
            $lockedOrder = Order::with('orderItems')->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($lockedRefund->status !== 'pending') {
                return $lockedRefund;
            }

            $oldStatus = $lockedOrder->status;

            if ($lockedOrder->status !== 'cancelled') {
                foreach ($lockedOrder->orderItems as $orderItem) {
                    if ($orderItem->status === 'cancelled') {
                        continue;
                    }

                    $stockItem = $orderItem->variant_id
                        ? Variant::whereKey($orderItem->variant_id)->lockForUpdate()->first()
                        : Product::whereKey($orderItem->product_id)->lockForUpdate()->first();

                    if ($stockItem && $stockItem->manage_stock) {
                        $stockItem->increment('stock_quantity', $orderItem->quantity);
                    }

                    $orderItem->update([
                        'status' => 'cancelled',
                        'cancelled_at' => now(),
                    ]);
                }

                $lockedOrder->update([
                    'status' => 'cancelled',
                    'cancelled_at' => now(),
                ]);

                event(new OrderStatusChanged($lockedOrder, $oldStatus, 'cancelled'));
            }

            $lockedRefund->update([
                'status' => 'processed',
                'paystack_refund_id' => isset($gatewayData['id']) ? (string) $gatewayData['id'] : null,
                'admin_note' => $adminNote,
                'processed_by' => $adminId,
                'processed_at' => now(),
            ]);

            app(PayoutService::class)->voidOrderEarnings($lockedOrder);

            return $lockedRefund->fresh(['order', 'user']);
        });
    }

    public function rejectRefund(Refund $refund, int $adminId, string $reason): Refund
    {
        if ($refund->status !== 'pending') {
            throw new InvalidArgumentException("Cannot reject refund in '{$refund->status}' status.");
        }

        $refund->update([
            'status' => 'rejected',
            'admin_note' => $reason,
            'processed_by' => $adminId,
            'processed_at' => now(),
        ]);

        return $refund->fresh(['order', 'user']);
    }
}
