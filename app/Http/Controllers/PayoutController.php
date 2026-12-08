<?php

namespace App\Http\Controllers;

use App\Models\Payout;
use App\Models\Seller;
use App\Models\SellerEarning;
use App\Services\PayoutService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use InvalidArgumentException;

class PayoutController extends ImprovedController
{
    public function __construct(private PayoutService $payoutService)
    {
    }

    /**
     * Seller paginated earnings history.
     * GET /api/seller/earnings
     */
    public function earnings(Request $request)
    {
        $seller = Seller::where('user_id', Auth::id())->first();
        if (!$seller) {
            return $this->respondWithError('Seller profile not found', 404);
        }

        $perPage = max(1, min((int) $request->input('per_page', 15), 100));
        $earnings = SellerEarning::where('seller_id', $seller->id)
            ->with(['orderItem.order:id,order_number,status,delivered_at'])
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return $this->respondWithSuccess('Seller earnings retrieved', 200, [
            'earnings' => $earnings->items(),
            'pagination' => [
                'current_page' => $earnings->currentPage(),
                'last_page' => $earnings->lastPage(),
                'per_page' => $earnings->perPage(),
                'total' => $earnings->total(),
                'has_more_pages' => $earnings->hasMorePages(),
            ],
        ]);
    }

    /**
     * Seller earnings summary.
     * GET /api/seller/earnings/summary
     */
    public function summary()
    {
        $seller = Seller::where('user_id', Auth::id())->first();
        if (!$seller) {
            return $this->respondWithError('Seller profile not found', 404);
        }

        return $this->respondWithSuccess(
            'Seller earnings summary retrieved',
            200,
            $this->payoutService->getSellerSummary($seller)
        );
    }

    /**
     * Seller payout history.
     * GET /api/seller/payouts
     */
    public function index(Request $request)
    {
        $seller = Seller::where('user_id', Auth::id())->first();
        if (!$seller) {
            return $this->respondWithError('Seller profile not found', 404);
        }

        $perPage = max(1, min((int) $request->input('per_page', 15), 100));
        $payouts = Payout::where('seller_id', $seller->id)
            ->orderBy('created_at', 'desc')
            ->paginate($perPage);

        return $this->respondWithSuccess('Seller payouts retrieved', 200, [
            'payouts' => $payouts->items(),
            'pagination' => [
                'current_page' => $payouts->currentPage(),
                'last_page' => $payouts->lastPage(),
                'per_page' => $payouts->perPage(),
                'total' => $payouts->total(),
                'has_more_pages' => $payouts->hasMorePages(),
            ],
        ]);
    }

    /**
     * Seller requests a payout.
     * POST /api/seller/payouts
     */
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'amount' => 'nullable|numeric|min:0.01',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $seller = Seller::where('user_id', Auth::id())->first();
        if (!$seller) {
            return $this->respondWithError('Seller profile not found', 404);
        }

        try {
            $amount = $request->filled('amount') ? (float) $request->input('amount') : null;
            $payout = $this->payoutService->requestPayout($seller, $amount);

            return $this->respondWithSuccess('Payout request submitted successfully', 201, $payout);
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        } catch (\Throwable $e) {
            return $this->respondWithError('Error requesting payout: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Admin lists pending/processing payouts.
     * GET /api/admin/payouts/pending
     */
    public function pending(Request $request)
    {
        $perPage = max(1, min((int) $request->input('per_page', 20), 100));

        $payouts = Payout::whereIn('status', ['pending', 'processing'])
            ->with(['seller:id,user_id,business_name', 'seller.user:id,username,email'])
            ->orderBy('created_at', 'asc')
            ->paginate($perPage);

        return $this->respondWithSuccess('Pending payouts retrieved', 200, [
            'payouts' => $payouts->items(),
            'pagination' => [
                'current_page' => $payouts->currentPage(),
                'last_page' => $payouts->lastPage(),
                'per_page' => $payouts->perPage(),
                'total' => $payouts->total(),
                'has_more_pages' => $payouts->hasMorePages(),
            ],
        ]);
    }

    /**
     * Admin marks a payout as processing.
     * POST /api/admin/payouts/{payout}/process
     */
    public function process(Payout $payout)
    {
        try {
            return $this->respondWithSuccess(
                'Payout marked as processing',
                200,
                $this->payoutService->markProcessing($payout)
            );
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        }
    }

    /**
     * Admin marks a payout as completed.
     * POST /api/admin/payouts/{payout}/complete
     */
    public function complete(Payout $payout)
    {
        try {
            return $this->respondWithSuccess(
                'Payout completed successfully',
                200,
                $this->payoutService->markCompleted($payout)
            );
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        }
    }

    /**
     * Admin marks a payout as failed.
     * POST /api/admin/payouts/{payout}/fail
     */
    public function fail(Request $request, Payout $payout)
    {
        $validator = Validator::make($request->all(), [
            'reason' => 'required|string|max:1000',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        try {
            return $this->respondWithSuccess(
                'Payout marked as failed',
                200,
                $this->payoutService->markFailed($payout, $request->input('reason'))
            );
        } catch (InvalidArgumentException $e) {
            return $this->respondWithError($e->getMessage(), 422);
        }
    }
}
