<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class ProductResource extends JsonResource
{
    public function toArray(Request $request): array
    {
        return [
            'id'          => $this->id,
            'name'        => $this->name,
            'slug'        => $this->slug,
            'description' => $this->description,
            'price'       => $this->price,

            // Discount info
            'discount_type'       => $this->discount_type,
            'discount_value'      => $this->discount_value,
            'discount_start'      => $this->discount_start,
            'discount_end'        => $this->discount_end,
            'has_active_discount' => $this->hasActiveDiscount(),
            'discount_amount'     => $this->getDiscountAmount(),
            'discounted_price'    => $this->getDiscountedPrice(),

            'seller'       => optional(
                $this->user && $this->user->relationLoaded('seller')
                    ? $this->user->seller
                    : ($this->user->seller ?? null)
            )->business_name,
            'status'        => $this->status,
            'denial_reason' => $this->when($this->denial_reason, $this->denial_reason),
            'is_featured'   => $this->is_featured,
            'stock_quantity'=> $this->stock_quantity,
            'manage_stock'  => $this->manage_stock,
            'created_at'    => $this->created_at,
            'updated_at'    => $this->updated_at,

            // Inventory
            'is_in_stock'    => $this->isInStock(),
            'is_out_of_stock'=> $this->isOutOfStock(),

            // Taxonomy
            'category' => $this->when($this->relationLoaded('category'), fn() => new CategoryResource($this->category)),
            'subcategory' => $this->when($this->relationLoaded('subcategory'), fn() => new SubcategoryResource($this->subcategory)),

            // Rooms (many-to-many, replaces single 'location')
            'locations' => LocationResource::collection($this->whenLoaded('locations')),

            // Images
            'images' => ImageResource::collection($this->whenLoaded('images')),

            // Variants — only included when loaded (detail view, not list)
            'variants' => $this->when($this->relationLoaded('variants'), function () {
                return $this->variants->map(function ($variant) {
                    return [
                        'id'             => $variant->id,
                        'name'           => $variant->name,
                        'price'          => $variant->price,
                        'manage_stock'   => $variant->manage_stock,
                        'stock_quantity' => $variant->stock_quantity,
                        'is_in_stock'    => $variant->isInStock(),
                        'images'         => ImageResource::collection($variant->whenLoaded('images')),
                        'attributes'     => $variant->relationLoaded('attributeValues')
                            ? $variant->attributeValues->map(fn($av) => [
                                'id'    => $av->attribute->id,
                                'name'  => $av->attribute->name,
                                'value' => [
                                    'id'             => $av->id,
                                    'name'           => $av->name,
                                    'representation' => $av->representation,
                                ],
                            ])
                            : [],
                    ];
                });
            }),

            // Attributes — selected values for this product
            'attributes' => $this->when($this->relationLoaded('attributeValues'), function () {
                return $this->attributeValues->map(function ($attributeValue) {
                    $pivotCustomValue = $attributeValue->pivot->custom_value ?? null;

                    return [
                        'id'         => $attributeValue->attribute->id,
                        'name'       => $attributeValue->attribute->name,
                        'value_type' => $attributeValue->attribute->value_type ?? 'options',
                        'value' => [
                            'id'             => $attributeValue->id,
                            'name'           => $attributeValue->name,
                            'representation' => $attributeValue->representation,
                            // Populated for number/text type attributes
                            'custom_value'   => $pivotCustomValue,
                        ],
                    ];
                });
            }),

            // Draft progress
            'completion_status'  => $this->when($this->status === 'draft', fn() => $this->getCompletionStatus()),
            'next_step'          => $this->when($this->status === 'draft', fn() => $this->getNextStep()),
            'progress_percentage'=> $this->when($this->status === 'draft', fn() => $this->getProgressPercentage()),

            // Reviews
            'review_summary' => [
                'overall_rating'              => $this->overall_rating,
                'average_value_for_money'     => $this->average_value_for_money,
                'average_true_to_description' => $this->average_true_to_description,
                'average_product_quality'     => $this->average_product_quality,
                'average_shipping'            => $this->average_shipping,
                'review_count'                => $this->when(
                    isset($this->active_reviews_count),
                    $this->active_reviews_count,
                    $this->reviews()->where('status', 'active')->whereNull('parent_review_id')->count()
                ),
            ],

            'latest_reviews' => $this->whenLoaded('reviews', function () {
                return $this->reviews
                    ->where('status', 'active')
                    ->whereNull('parent_review_id')
                    ->sortByDesc('created_at')
                    ->take(3)
                    ->values()
                    ->map(function ($review) {
                        $sum = $review->value_for_money + $review->true_to_description + $review->product_quality + $review->shipping;
                        return [
                            'id'   => $review->id,
                            'user' => $review->user ? [
                                'id'       => $review->user->id,
                                'username' => $review->user->username,
                            ] : null,
                            'value_for_money'      => $review->value_for_money,
                            'true_to_description'  => $review->true_to_description,
                            'product_quality'      => $review->product_quality,
                            'shipping'             => $review->shipping,
                            'overall_rating'       => $sum > 0 ? round($sum / 4, 2) : null,
                            'comment'              => $review->comment,
                            'images'               => array_values(is_array($review->images) ? $review->images : []),
                            'verified_purchase'    => (bool) ($review->verified_purchase ?? false),
                            'created_at'           => $review->created_at,
                            'replies'              => $review->replies->map(fn($reply) => [
                                'id'         => $reply->id,
                                'user'       => $reply->user ? [
                                    'id'       => $reply->user->id,
                                    'username' => $reply->user->username,
                                ] : null,
                                'comment'    => $reply->comment,
                                'created_at' => $reply->created_at,
                            ]),
                        ];
                    });
            }),
        ];
    }
}
