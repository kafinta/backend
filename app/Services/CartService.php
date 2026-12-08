<?php

namespace App\Services;

use App\Models\Cart;
use App\Models\CartItem;
use App\Models\Product;
use App\Models\Variant;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\Str;

class CartService
{

    /**
     * Get the current cart for the user or session
     *
     * @param string|null $sessionId Optional session ID for guest carts
     * @return Cart
     */
    public function getCurrentCart($sessionId = null)
    {
        if (Auth::check()) {
            // User is logged in, get or create their cart
            $cart = Cart::firstOrCreate(
                ['user_id' => Auth::id()],
                ['session_id' => null]
            );

            \Log::info('User Cart Retrieved', [
                'cart_id' => $cart->id,
                'user_id' => $cart->user_id
            ]);

            return $cart;
        }

        // User is a guest
        if ($sessionId) {
            // Try to find an existing cart with this session ID
            $cart = Cart::where('session_id', $sessionId)->first();

            if ($cart) {
                // Check if the cart is expired
                if ($cart->isExpired()) {
                    \Log::info('Found expired guest cart, refreshing expiration', [
                        'cart_id' => $cart->id,
                        'session_id' => $sessionId,
                        'expired_at' => $cart->expires_at
                    ]);
                }

                // Reset the expiration date to 30 days from now
                $oldExpiresAt = $cart->expires_at ? $cart->expires_at->toIso8601String() : null;
                $cart->extendExpiration(30);
                $cart->save();

                \Log::info('Found existing guest cart, reset expiration', [
                    'cart_id' => $cart->id,
                    'session_id' => $sessionId,
                    'old_expires_at' => $oldExpiresAt,
                    'new_expires_at' => $cart->expires_at->toIso8601String(),
                    'expires_in_days' => now()->diffInDays($cart->expires_at)
                ]);

                return $cart;
            }
        }

        // Create a new cart with a new session ID and expiration date
        $newSessionId = Str::uuid()->toString();

        $cart = Cart::create([
            'session_id' => $newSessionId,
            'user_id' => null,
            'expires_at' => now()->addDays(30) // Set expiration to 30 days from now
        ]);

        \Log::info('Created new guest cart', [
            'cart_id' => $cart->id,
            'session_id' => $newSessionId,
            'expires_at' => $cart->expires_at
        ]);

        return $cart;
    }

    /**
     * Add a product to the cart
     */
    public function addProductToCart($productId, $quantity = 1, $sessionId = null)
    {
        $cart    = $this->getCurrentCart($sessionId);
        $product = Product::findOrFail($productId);

        // Availability check before entering the transaction
        if ($product->status !== 'active') {
            throw new \Exception("'{$product->name}' is not available.");
        }

        return DB::transaction(function () use ($cart, $product, $productId, $quantity) {
            $cart = Cart::whereKey($cart->id)->lockForUpdate()->firstOrFail();

            if ($product->manage_stock) {
                $alreadyInCart = $cart->cartItems()
                    ->where('product_id', $productId)
                    ->whereNull('variant_id')
                    ->value('quantity') ?? 0;

                $available = $product->stock_quantity - $alreadyInCart;
                if ($available < $quantity) {
                    throw new \Exception(
                        "Only {$available} unit(s) of '{$product->name}' are available.",
                        $available
                    );
                }
            }

            $cartItem = $cart->cartItems()
                ->where('product_id', $productId)
                ->whereNull('variant_id')
                ->first();

            if ($cartItem) {
                $cartItem->increment('quantity', $quantity);
            } else {
                $cartItem = $cart->cartItems()->create([
                    'product_id' => $productId,
                    'variant_id' => null,
                    'quantity'   => $quantity,
                ]);
            }

            return $cartItem->refresh();
        });
    }

    /**
     * Add a variant to the cart
     */
    public function addVariantToCart($variantId, $quantity = 1, $sessionId = null)
    {
        $cart    = $this->getCurrentCart($sessionId);
        $variant = Variant::with('product')->findOrFail($variantId);
        $product = $variant->product;

        if ($product->status !== 'active') {
            throw new \Exception("'{$product->name}' is not available.");
        }

        return DB::transaction(function () use ($cart, $variant, $product, $variantId, $quantity) {
            $cart = Cart::whereKey($cart->id)->lockForUpdate()->firstOrFail();

            if ($variant->manage_stock) {
                $alreadyInCart = $cart->cartItems()
                    ->where('variant_id', $variantId)
                    ->value('quantity') ?? 0;

                $available = $variant->stock_quantity - $alreadyInCart;
                if ($available < $quantity) {
                    throw new \Exception(
                        "Only {$available} unit(s) of '{$product->name} - {$variant->name}' are available.",
                        $available
                    );
                }
            }

            $cartItem = $cart->cartItems()
                ->where('variant_id', $variantId)
                ->first();

            if ($cartItem) {
                $cartItem->increment('quantity', $quantity);
            } else {
                $cartItem = $cart->cartItems()->create([
                    'product_id' => $product->id,
                    'variant_id' => $variantId,
                    'quantity'   => $quantity,
                ]);
            }

            return $cartItem->refresh();
        });
    }

    /**
     * Update cart item quantity
     *
     * @param int $cartItemId
     * @param int $quantity
     * @return CartItem
     */
    public function updateCartItemQuantity($cartItemId, $quantity, $sessionId = null)
    {
        $cart = $this->getCurrentCart($sessionId);

        return DB::transaction(function () use ($cart, $cartItemId, $quantity) {
            $cart = Cart::whereKey($cart->id)->lockForUpdate()->firstOrFail();
            $cartItem = $cart->cartItems()->with(['product', 'variant'])->findOrFail($cartItemId);

            $product = $cartItem->product;
            $variant = $cartItem->variant;

            if (!$product || $product->status !== 'active') {
                $name = $product ? $product->name : 'This item';
                throw new \Exception("'{$name}' is not available.");
            }

            $stockItem = $variant ?: $product;
            if ($stockItem->manage_stock && $stockItem->stock_quantity < $quantity) {
                $available = max(0, (int) $stockItem->stock_quantity);
                $label = $variant ? "{$product->name} - {$variant->name}" : $product->name;
                throw new \Exception(
                    "Only {$available} unit(s) of '{$label}' are available.",
                    $available
                );
            }

            $cartItem->update([
                'quantity' => $quantity
            ]);

            return $cartItem->refresh();
        });
    }

    /**
     * Remove an item from the cart
     *
     * @param int $cartItemId
     * @return bool
     */
    public function removeCartItem($cartItemId, $sessionId = null)
    {
        $cart = $this->getCurrentCart($sessionId);
        $cartItem = $cart->cartItems()->findOrFail($cartItemId);

        return $cartItem->delete();
    }

    /**
     * Clear all items from the cart
     *
     * @return bool
     */
    public function clearCart($sessionId = null)
    {
        $cart = $this->getCurrentCart($sessionId);

        return $cart->cartItems()->delete();
    }

    /**
     * Get cart contents with product/variant details
     *
     * @param string|null $sessionId
     * @param Cart|null $cart
     * @return array
     */
    public function getCartContents($sessionId = null, ?Cart $cart = null)
    {
        if (!$cart) {
            $cart = $this->getCurrentCart($sessionId);
        }

        $cartItems = $cart->cartItems()
            ->with(['product.images', 'variant.images', 'variant.attributeValues.attribute'])
            ->get();

        $items = [];
        $totalPrice = 0;

        foreach ($cartItems as $cartItem) {
            $product = $cartItem->product;
            $price = $cartItem->variant ? $cartItem->variant->price : ($product->hasActiveDiscount() ? $product->getDiscountedPrice() : $product->price);
            $original_price = $cartItem->variant ? $cartItem->variant->price : $product->price;
            $discount_amount = $cartItem->variant ? 0 : ($product->hasActiveDiscount() ? $product->getDiscountAmount() : 0);
            $subtotal = $price * $cartItem->quantity;
            $totalPrice += $subtotal;

            $cartItem->price = $price;
            $cartItem->original_price = $original_price;
            $cartItem->discount_amount = $discount_amount;
            $cartItem->subtotal = $subtotal;
            $this->populateAvailabilityMetadata($cartItem);

            $item = [
                'id' => $cartItem->id,
                'quantity' => $cartItem->quantity,
                'price' => $price,
                'original_price' => $original_price,
                'discount_amount' => $discount_amount,
                'subtotal' => $subtotal,
                'product' => [
                    'id' => $product->id,
                    'name' => $product->name,
                    'image' => $product->images->first() ? $product->images->first()->path : null,
                    'has_active_discount' => $product->hasActiveDiscount(),
                    'discount_type' => $product->discount_type,
                    'discount_value' => $product->discount_value,
                    'discount_start' => $product->discount_start,
                    'discount_end' => $product->discount_end,
                ],
                'variant' => null
            ];

            if ($cartItem->variant) {
                $item['variant'] = [
                    'id' => $cartItem->variant->id,
                    'name' => $cartItem->variant->name,
                    'image' => $cartItem->variant->images->first() ? $cartItem->variant->images->first()->path : null,
                    'attributes' => $cartItem->variant->attributeValues->map(function ($value) {
                        return [
                            'name' => $value->attribute->name,
                            'value' => $value->name
                        ];
                    })
                ];
            }

            $items[] = $item;
        }

        $cart->setRelation('cartItems', $cartItems);

        $result = [
            'items' => $items,
            'total_price' => $totalPrice,
            'item_count' => $cartItems->count(),
            'total_quantity' => $cartItems->sum('quantity'),
            'totals' => [
                'total_price' => $totalPrice,
                'item_count' => $cartItems->count(),
                'total_quantity' => $cartItems->sum('quantity'),
            ],
        ];

        if (!Auth::check() && $cart->session_id) {
            $result['session_id'] = $cart->session_id;

            if ($cart->expires_at) {
                $result['expires_at'] = $cart->expires_at->toIso8601String();
                $result['expires_in_days'] = now()->diffInDays($cart->expires_at, false);
            }
        }

        \Log::info('Cart Contents', [
            'cart_id' => $cart->id,
            'session_id' => $cart->session_id,
            'user_id' => $cart->user_id,
            'is_authenticated' => Auth::check(),
            'item_count' => $cartItems->count(),
            'total_price' => $totalPrice,
            'expires_at' => $cart->expires_at ? $cart->expires_at->toIso8601String() : null,
            'expires_in_days' => $cart->expires_at ? now()->diffInDays($cart->expires_at, false) : null
        ]);

        return $result;
    }

    /**
     * Transfer a guest cart to a user cart after login
     *
     * @param string $sessionId
     * @param int $userId
     * @return Cart|null
     */
    public function transferGuestCart($sessionId, $userId)
    {
        // Find the guest cart
        $guestCart = Cart::where('session_id', $sessionId)->first();

        if (!$guestCart || $guestCart->cartItems->isEmpty()) {
            return null;
        }

        // Find or create the user cart
        $userCart = Cart::firstOrCreate(
            ['user_id' => $userId],
            ['session_id' => null]
        );

        // Transfer items from guest cart to user cart
        foreach ($guestCart->cartItems()->with(['product', 'variant'])->get() as $guestItem) {
            $product = $guestItem->product;
            $variant = $guestItem->variant;

            if (!$product || $product->status !== 'active') {
                continue;
            }
            if ($guestItem->variant_id && (!$variant || $variant->product_id !== $product->id)) {
                continue;
            }

            $stockItem = $variant ?: $product;

            // Check if the same product/variant is already in the user's cart
            $existingItem = $userCart->cartItems()
                ->where('product_id', $guestItem->product_id)
                ->where('variant_id', $guestItem->variant_id)
                ->first();

            $targetQuantity = ($existingItem ? $existingItem->quantity : 0) + $guestItem->quantity;
            if ($stockItem->manage_stock) {
                $targetQuantity = min($targetQuantity, max(0, (int) $stockItem->stock_quantity));
            }

            if ($targetQuantity <= 0) {
                continue;
            }

            if ($existingItem) {
                $existingItem->update([
                    'quantity' => $targetQuantity
                ]);
            } else {
                $userCart->cartItems()->create([
                    'product_id' => $guestItem->product_id,
                    'variant_id' => $guestItem->variant_id,
                    'quantity' => $targetQuantity
                ]);
            }
        }

        // Delete the guest cart
        $guestCart->delete();

        return $userCart;
    }

    /**
     * Populate pricing and stock/availability metadata on a CartItem for CartItemResource.
     */
    public function populateAvailabilityMetadata(CartItem $cartItem): void
    {
        $product = $cartItem->product;
        $variant = $cartItem->variant;

        if (!$product || $product->status !== 'active' || ($cartItem->variant_id && (!$variant || $variant->product_id !== $product->id))) {
            $cartItem->is_available = false;
            $cartItem->stock_status = 'unavailable';
            $cartItem->max_quantity = 0;
            return;
        }

        $stockItem = $variant ?: $product;
        $cartItem->is_available = $stockItem->isInStock($cartItem->quantity);

        if (!$stockItem->manage_stock) {
            $cartItem->stock_status = 'in_stock';
            $cartItem->max_quantity = null;
        } elseif ($stockItem->stock_quantity <= 0) {
            $cartItem->stock_status = 'out_of_stock';
            $cartItem->max_quantity = 0;
        } elseif ($stockItem->stock_quantity <= 5) {
            $cartItem->stock_status = 'low_stock';
            $cartItem->max_quantity = (int) $stockItem->stock_quantity;
        } else {
            $cartItem->stock_status = 'in_stock';
            $cartItem->max_quantity = (int) $stockItem->stock_quantity;
        }
    }
}
