<?php

namespace App\Services;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Payout;
use App\Models\Seller;
use App\Models\SellerEarning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PayoutService
{
    public function __construct(private ?PaystackPaymentService $paystackPaymentService = null)
    {
        $this->paystackPaymentService = $paystackPaymentService ?? app(PaystackPaymentService::class);
    }

    public function recordOrderItemEarning(OrderItem $orderItem): ?SellerEarning
    {
        $product = $orderItem->product()->with('user.seller')->first();
        $seller = $product?->user?->seller;

        if (!$seller) {
            return null;
        }

        $feeRate = (float) config('checkout.platform_fee_rate', 0.10);
        $holdHours = max(0, (int) config('checkout.escrow_hold_hours', 48));
        $gross = round((float) $orderItem->subtotal, 2);
        $fee = round($gross * $feeRate, 2);
        $net = round($gross - $fee, 2);

        $availableAt = now()->addHours($holdHours);
        $order = $orderItem->order;
        $canReleaseImmediately = $holdHours === 0 || ($order && $order->buyer_confirmed_at !== null && !$order->hasOpenRefundOrDispute());

        return SellerEarning::firstOrCreate(
            ['order_item_id' => $orderItem->id],
            [
                'seller_id' => $seller->id,
                'gross_amount' => $gross,
                'platform_fee' => $fee,
                'net_amount' => $net,
                'status' => $canReleaseImmediately ? 'available' : 'pending',
                'available_at' => $canReleaseImmediately ? now() : $availableAt,
                'released_at' => $canReleaseImmediately ? now() : null,
            ]
        );
    }

    /**
     * Release pending escrow earnings for a specific order when no open refund or dispute exists.
     */
    public function releaseOrderEarnings(Order $order): int
    {
        if ($order->hasOpenRefundOrDispute()) {
            return 0;
        }

        $orderItemIds = $order->orderItems()->pluck('id');
        if ($orderItemIds->isEmpty()) {
            return 0;
        }

        return SellerEarning::whereIn('order_item_id', $orderItemIds)
            ->where('status', 'pending')
            ->update([
                'status' => 'available',
                'available_at' => now(),
                'released_at' => now(),
            ]);
    }

    /**
     * Mark pending escrow earnings for an order as refunded when a dispute/refund resolves for the buyer.
     */
    public function voidOrderEarnings(Order $order): int
    {
        $orderItemIds = $order->orderItems()->pluck('id');
        if ($orderItemIds->isEmpty()) {
            return 0;
        }

        return SellerEarning::whereIn('order_item_id', $orderItemIds)
            ->where('status', 'pending')
            ->update([
                'status' => 'refunded',
            ]);
    }

    /**
     * Auto-release mature escrow earnings whose hold window has elapsed with no open refund/dispute.
     */
    public function releaseMatureEscrowEarnings(): int
    {
        $released = 0;

        SellerEarning::query()
            ->where('status', 'pending')
            ->whereNotNull('available_at')
            ->where('available_at', '<=', now())
            ->with('orderItem.order')
            ->orderBy('id')
            ->chunkById(100, function ($earnings) use (&$released) {
                foreach ($earnings as $earning) {
                    $order = $earning->orderItem?->order;
                    if ($order && $order->hasOpenRefundOrDispute()) {
                        continue;
                    }

                    $earning->update([
                        'status' => 'available',
                        'released_at' => now(),
                    ]);
                    $released++;
                }
            });

        return $released;
    }

    public function getSellerSummary(Seller $seller): array
    {
        $pendingEarnings = (float) SellerEarning::where('seller_id', $seller->id)
            ->where('status', 'pending')
            ->sum('net_amount');

        $earnedAvailableAndPaid = (float) SellerEarning::where('seller_id', $seller->id)
            ->whereIn('status', ['available', 'paid_out'])
            ->sum('net_amount');

        $totalGross = (float) SellerEarning::where('seller_id', $seller->id)->sum('gross_amount');
        $totalFees = (float) SellerEarning::where('seller_id', $seller->id)->sum('platform_fee');
        $totalNet = (float) SellerEarning::where('seller_id', $seller->id)->sum('net_amount');

        $reservedPayouts = (float) Payout::where('seller_id', $seller->id)
            ->whereIn('status', ['pending', 'processing'])
            ->sum('amount');

        $paidOut = (float) Payout::where('seller_id', $seller->id)
            ->where('status', 'completed')
            ->sum('amount');

        $available = max(0.0, round($earnedAvailableAndPaid - $reservedPayouts - $paidOut, 2));

        return [
            'available' => $available,
            'pending' => round($pendingEarnings, 2),
            'processing_payouts' => round($reservedPayouts, 2),
            'paid_out' => round($paidOut, 2),
            'total_gross' => round($totalGross, 2),
            'total_fees' => round($totalFees, 2),
            'total_net' => round($totalNet, 2),
        ];
    }

    public function requestPayout(Seller $seller, ?float $requestedAmount = null): Payout
    {
        return DB::transaction(function () use ($seller, $requestedAmount) {
            $lockedSeller = Seller::whereKey($seller->id)->lockForUpdate()->firstOrFail();

            if ($lockedSeller->phone_verified_at === null) {
                throw new InvalidArgumentException('Verify your phone number via SMS OTP before requesting a payout.');
            }

            if ($lockedSeller->kyc_status !== 'approved' && $lockedSeller->kyc_verified_at === null) {
                throw new InvalidArgumentException('Complete and verify your KYC before requesting a payout.');
            }

            $bankCode = $lockedSeller->bank_code ?: $lockedSeller->bank_routing_number;
            if (empty($lockedSeller->bank_account_number) || empty($bankCode)) {
                throw new InvalidArgumentException('Complete your bank payout details before requesting a withdrawal.');
            }

            $summary = $this->getSellerSummary($lockedSeller);
            $available = $summary['available'];

            if ($available <= 0) {
                throw new InvalidArgumentException('No available balance to withdraw.');
            }

            $amount = $requestedAmount !== null ? round($requestedAmount, 2) : $available;

            if ($amount <= 0) {
                throw new InvalidArgumentException('Payout amount must be greater than zero.');
            }

            if ($amount > $available) {
                throw new InvalidArgumentException("Requested amount exceeds available balance ({$available}).");
            }

            do {
                $reference = 'PAY-' . Str::upper(Str::random(12));
            } while (Payout::where('reference', $reference)->exists());

            $payout = Payout::create([
                'seller_id' => $lockedSeller->id,
                'amount' => $amount,
                'bank_name' => $lockedSeller->bank_name,
                'bank_code' => $bankCode,
                'account_number' => $lockedSeller->bank_account_number,
                'account_name' => $lockedSeller->bank_account_name,
                'status' => 'pending',
                'reference' => $reference,
            ]);

            if (config('checkout.auto_payouts', false)) {
                return $this->dispatchPaystackTransfer($payout);
            }

            return $payout;
        });
    }

    /**
     * Initiate a Paystack Transfer for a pending payout when automated payouts are enabled.
     */
    public function dispatchPaystackTransfer(Payout $payout): Payout
    {
        try {
            $recipientCode = $payout->paystack_recipient_code;
            if (!$recipientCode) {
                $recipient = $this->paystackPaymentService->createTransferRecipient(
                    $payout->account_name ?: ($payout->seller?->business_name ?? 'Kafinta Seller'),
                    $payout->account_number,
                    (string) $payout->bank_code
                );
                $recipientCode = $recipient['recipient_code'] ?? null;
            }

            if (!$recipientCode) {
                throw new InvalidArgumentException('Paystack did not return a transfer recipient code.');
            }

            $transfer = $this->paystackPaymentService->initiateTransfer(
                $recipientCode,
                (int) round(((float) $payout->amount) * 100),
                $payout->reference,
                "Kafinta payout {$payout->reference}"
            );

            $payout->update([
                'status' => 'processing',
                'paystack_recipient_code' => $recipientCode,
                'paystack_transfer_code' => $transfer['transfer_code'] ?? null,
                'failure_reason' => null,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Automated Paystack transfer failed; queued for manual review', [
                'payout_id' => $payout->id,
                'reference' => $payout->reference,
                'error' => $e->getMessage(),
            ]);

            $payout->update([
                'failure_reason' => $e->getMessage(),
            ]);
        }

        return $payout->fresh();
    }

    public function markProcessing(Payout $payout): Payout
    {
        if ($payout->status !== 'pending') {
            throw new InvalidArgumentException("Cannot mark payout as processing from '{$payout->status}'.");
        }

        $payout->update([
            'status' => 'processing',
        ]);

        return $payout->fresh('seller.user:id,username,email');
    }

    public function markCompleted(Payout $payout): Payout
    {
        if (!in_array($payout->status, ['pending', 'processing'], true)) {
            throw new InvalidArgumentException("Cannot complete payout from '{$payout->status}'.");
        }

        return DB::transaction(function () use ($payout) {
            $lockedPayout = Payout::whereKey($payout->id)->lockForUpdate()->firstOrFail();
            $lockedPayout->update([
                'status' => 'completed',
                'failure_reason' => null,
                'processed_at' => now(),
            ]);

            $seller = Seller::findOrFail($lockedPayout->seller_id);
            $summary = $this->getSellerSummary($seller);
            if ($summary['available'] <= 0.0) {
                SellerEarning::where('seller_id', $seller->id)
                    ->where('status', 'available')
                    ->update([
                        'status' => 'paid_out',
                        'payout_id' => $lockedPayout->id,
                    ]);
            }

            return $lockedPayout->fresh('seller.user:id,username,email');
        });
    }

    public function markFailed(Payout $payout, string $reason): Payout
    {
        if (!in_array($payout->status, ['pending', 'processing'], true)) {
            throw new InvalidArgumentException("Cannot fail payout from '{$payout->status}'.");
        }

        return DB::transaction(function () use ($payout, $reason) {
            $lockedPayout = Payout::whereKey($payout->id)->lockForUpdate()->firstOrFail();

            SellerEarning::where('payout_id', $lockedPayout->id)
                ->update([
                    'status' => 'available',
                    'payout_id' => null,
                ]);

            $lockedPayout->update([
                'status' => 'failed',
                'failure_reason' => $reason,
                'processed_at' => now(),
            ]);

            return $lockedPayout->fresh('seller.user:id,username,email');
        });
    }
}
