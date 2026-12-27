<?php

namespace App\Services;

use App\Models\OrderItem;
use App\Models\Payout;
use App\Models\Seller;
use App\Models\SellerEarning;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;

class PayoutService
{
    public function recordOrderItemEarning(OrderItem $orderItem): ?SellerEarning
    {
        $product = $orderItem->product()->with('user.seller')->first();
        $seller = $product?->user?->seller;

        if (!$seller) {
            return null;
        }

        $feeRate = (float) config('checkout.platform_fee_rate', 0.10);
        $gross = round((float) $orderItem->subtotal, 2);
        $fee = round($gross * $feeRate, 2);
        $net = round($gross - $fee, 2);

        return SellerEarning::firstOrCreate(
            ['order_item_id' => $orderItem->id],
            [
                'seller_id' => $seller->id,
                'gross_amount' => $gross,
                'platform_fee' => $fee,
                'net_amount' => $net,
                'status' => 'available',
                'available_at' => now(),
            ]
        );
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

            return Payout::create([
                'seller_id' => $lockedSeller->id,
                'amount' => $amount,
                'bank_name' => $lockedSeller->bank_name,
                'bank_code' => $bankCode,
                'account_number' => $lockedSeller->bank_account_number,
                'account_name' => $lockedSeller->bank_account_name,
                'status' => 'pending',
                'reference' => $reference,
            ]);
        });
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
