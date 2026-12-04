<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class SubcategoryResource extends JsonResource
{
    public function toArray($request)
    {
        return [
            'id'         => $this->id,
            'name'       => $this->name,
            'slug'       => $this->slug,
            'image_path' => $this->image_path,
            'category'   => $this->when($this->relationLoaded('category'), fn() => new CategoryResource($this->category)),

            // locations is editorial metadata — only included when explicitly loaded (show/admin)
            'locations'  => LocationResource::collection($this->whenLoaded('locations')),

            // Attributes with their subcategory-specific pivot flags (is_required, is_filterable)
            'attributes' => $this->when($this->relationLoaded('attributes'), function () {
                return $this->attributes->map(function ($attribute) {
                    return [
                        'id'                   => $attribute->id,
                        'name'                 => $attribute->name,
                        'slug'                 => $attribute->slug,
                        'value_type'           => $attribute->value_type ?? 'options',
                        'is_variant_generator' => $attribute->is_variant_generator,
                        'help_text'            => $attribute->pivot->help_text ?? $attribute->help_text,
                        'sort_order'           => $attribute->pivot->sort_order ?? $attribute->sort_order,
                        'display_order'        => $attribute->pivot->display_order ?? 0,
                        'is_required'          => (bool) ($attribute->pivot->is_required ?? false),
                        'is_filterable'        => (bool) ($attribute->pivot->is_filterable ?? false),
                        'values'               => $attribute->relationLoaded('values')
                            ? AttributeValueResource::collection($attribute->values)
                            : [],
                    ];
                });
            }),
        ];
    }
}
