<?php

namespace App\Http\Controllers;

use App\Http\Controllers\ImprovedController;
use App\Models\Product;
use App\Models\Variant;
use App\Services\InventoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class InventoryController extends ImprovedController
{
    protected $inventoryService;

    public function __construct(InventoryService $inventoryService)
    {
        $this->inventoryService = $inventoryService;
    }

    /**
     * Get inventory summary for authenticated seller
     */
    public function getSummary(Request $request)
    {
        try {
            $sellerId = auth()->id();
            $summary = $this->inventoryService->getInventorySummary($sellerId);

            return $this->respondWithSuccess('Inventory summary retrieved successfully', 200, $summary);
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to get inventory summary: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get out of stock products for authenticated seller
     */
    public function getOutOfStockProducts(Request $request)
    {
        try {
            $sellerId = auth()->id();
            $products = $this->inventoryService->getOutOfStockProducts($sellerId);

            return $this->respondWithSuccess('Out of stock products retrieved successfully', 200, $products);
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to get out of stock products: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Get out of stock variants for authenticated seller
     */
    public function getOutOfStockVariants(Request $request)
    {
        try {
            $sellerId = auth()->id();
            $variants = $this->inventoryService->getOutOfStockVariants($sellerId);

            return $this->respondWithSuccess('Out of stock variants retrieved successfully', 200, $variants);
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to get out of stock variants: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Adjust stock for a specific product
     */
    public function adjustProductStock(Request $request, Product $product)
    {
        try {
            // Check if user owns this product or is admin
            if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $validator = Validator::make($request->all(), [
                'quantity' => 'required|integer',
                'reason' => 'sometimes|string|max:255'
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $quantity = $request->input('quantity');
            $reason = $request->input('reason', 'Manual adjustment');

            if ($product->manage_stock && ($product->stock_quantity + $quantity) < 0) {
                return $this->respondWithError('Resulting stock quantity cannot be negative.', 422);
            }

            $previousStock = (int) $product->stock_quantity;
            $result = $product->adjustStock($quantity, $reason);

            if ($result) {
                $freshProduct = $product->fresh();
                if ($freshProduct->manage_stock) {
                    $this->inventoryService->notifyIfThresholdCrossed(
                        $freshProduct,
                        $previousStock,
                        (int) $freshProduct->stock_quantity
                    );
                }

                return $this->respondWithSuccess(
                    'Stock adjusted successfully',
                    200,
                    [
                        'product_id' => $product->id,
                        'new_stock_quantity' => $freshProduct->stock_quantity,
                        'adjustment' => $quantity,
                        'reason' => $reason
                    ]
                );
            } else {
                return $this->respondWithError('Failed to adjust stock', 500);
            }
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to adjust product stock: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Adjust stock for a specific variant
     */
    public function adjustVariantStock(Request $request, Variant $variant)
    {
        try {
            // Check if user owns this variant's product or is admin
            if ($variant->product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $validator = Validator::make($request->all(), [
                'quantity' => 'required|integer',
                'reason' => 'sometimes|string|max:255'
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $quantity = $request->input('quantity');
            $reason = $request->input('reason', 'Manual adjustment');

            if ($variant->manage_stock && ($variant->stock_quantity + $quantity) < 0) {
                return $this->respondWithError('Resulting stock quantity cannot be negative.', 422);
            }

            $previousStock = (int) $variant->stock_quantity;
            $result = $variant->adjustStock($quantity, $reason);

            if ($result) {
                $freshVariant = $variant->fresh('product');
                if ($freshVariant->manage_stock && $freshVariant->product) {
                    $this->inventoryService->notifyIfThresholdCrossed(
                        $freshVariant->product,
                        $previousStock,
                        (int) $freshVariant->stock_quantity
                    );
                }

                return $this->respondWithSuccess(
                    'Stock adjusted successfully',
                    200,
                    [
                        'variant_id' => $variant->id,
                        'new_stock_quantity' => $freshVariant->stock_quantity,
                        'adjustment' => $quantity,
                        'reason' => $reason
                    ]
                );
            } else {
                return $this->respondWithError('Failed to adjust stock', 500);
            }
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to adjust variant stock: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Bulk stock adjustment
     */
    public function bulkAdjustment(Request $request)
    {
        try {
            $validator = Validator::make($request->all(), [
                'adjustments' => 'required|array',
                'adjustments.*.type' => 'required|in:product,variant',
                'adjustments.*.id' => 'required|integer',
                'adjustments.*.quantity' => 'required|integer'
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $adjustments = $request->input('adjustments');

            $isAdmin = auth()->user()->hasRole('admin');
            // Verify ownership and resulting non-negative stock before processing
            foreach ($adjustments as $adjustment) {
                if ($adjustment['type'] === 'product') {
                    $product = Product::find($adjustment['id']);
                    if (!$product || (!$isAdmin && $product->user_id !== auth()->id())) {
                        return $this->respondWithError('Unauthorized access to product ID: ' . $adjustment['id'], 403);
                    }
                    if ($product->manage_stock && ($product->stock_quantity + $adjustment['quantity']) < 0) {
                        return $this->respondWithError('Resulting stock quantity cannot be negative for product ID: ' . $adjustment['id'], 422);
                    }
                } else {
                    $variant = Variant::find($adjustment['id']);
                    if (!$variant || (!$isAdmin && $variant->product->user_id !== auth()->id())) {
                        return $this->respondWithError('Unauthorized access to variant ID: ' . $adjustment['id'], 403);
                    }
                    if ($variant->manage_stock && ($variant->stock_quantity + $adjustment['quantity']) < 0) {
                        return $this->respondWithError('Resulting stock quantity cannot be negative for variant ID: ' . $adjustment['id'], 422);
                    }
                }
            }

            $result = $this->inventoryService->bulkStockAdjustment($adjustments);

            if ($result) {
                return $this->respondWithSuccess(
                    'Bulk stock adjustment completed successfully',
                    200,
                    [
                        'processed_count' => count($adjustments)
                    ]
                );
            } else {
                return $this->respondWithError('Failed to process bulk adjustment', 500);
            }
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to process bulk adjustment: ' . $e->getMessage(), 500);
        }
    }

    /**
     * Set stock management for a product
     */
    public function setProductStockManagement(Request $request, Product $product)
    {
        try {
            // Check if user owns this product or is admin
            if ($product->user_id !== auth()->id() && !auth()->user()->hasRole('admin')) {
                return $this->respondWithError('Unauthorized', 403);
            }

            $validator = Validator::make($request->all(), [
                'manage_stock' => 'required|boolean',
                'stock_quantity' => 'sometimes|integer|min:0'
            ]);

            if ($validator->fails()) {
                return $this->respondWithError($validator->errors(), 422);
            }

            $product->manage_stock = $request->input('manage_stock');

            if ($request->has('stock_quantity')) {
                $product->stock_quantity = $request->input('stock_quantity');
            }

            $product->save();

            return $this->respondWithSuccess(
                'Stock management settings updated successfully',
                200,
                [
                    'product_id' => $product->id,
                    'manage_stock' => $product->manage_stock,
                    'stock_quantity' => $product->stock_quantity
                ]
            );
        } catch (\Exception $e) {
            return $this->respondWithError('Failed to update stock management: ' . $e->getMessage(), 500);
        }
    }
}
