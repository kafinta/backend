<?php

namespace App\Http\Resources;

use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class AttributeResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray($request)
    {
        return [
            'id'                   => $this->id,
            'name'                 => $this->name,
            'slug'                 => $this->slug,
            'value_type'           => $this->value_type ?? 'options',
            'is_variant_generator' => $this->is_variant_generator,
            'help_text'            => $this->help_text,
            'sort_order'           => $this->sort_order,
            // is_filterable and is_required come from the pivot when loaded via subcategory relation
            'is_filterable'        => $this->when(isset($this->pivot), $this->pivot->is_filterable ?? false),
            'is_required'          => $this->when(isset($this->pivot), $this->pivot->is_required ?? false),
            'values'               => AttributeValueResource::collection($this->whenLoaded('values')),
        ];
    }
}
