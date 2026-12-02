<?php

namespace App\Http\Controllers;

use App\Http\Controllers\ImprovedController;
use App\Models\Attribute;
use App\Models\Subcategory;
use App\Http\Resources\AttributeResource;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class AttributeController extends ImprovedController
{
    public function index(Request $request)
    {
        $query = Attribute::query();

        if ($request->has('is_variant_generator')) {
            $query->where('is_variant_generator', $request->boolean('is_variant_generator'));
        }

        if ($request->has('value_type')) {
            $query->where('value_type', $request->input('value_type'));
        }

        $query->ordered();

        $attributes = $query->paginate($request->input('per_page', 15));

        return $this->respondWithSuccess('Attributes fetched successfully', 200, [
            'data' => AttributeResource::collection($attributes->items()),
            'pagination' => [
                'current_page' => $attributes->currentPage(),
                'last_page'    => $attributes->lastPage(),
                'per_page'     => $attributes->perPage(),
                'total'        => $attributes->total(),
            ],
        ]);
    }

    public function show($id)
    {
        $attribute = Attribute::with('values')->findOrFail($id);
        return $this->respondWithSuccess('Attribute fetched successfully', 200, new AttributeResource($attribute));
    }

    public function showBySlug($slug)
    {
        $attribute = Attribute::where('slug', $slug)->with('values')->first();
        if (!$attribute) {
            return $this->respondWithError('Attribute not found', 404);
        }
        return $this->respondWithSuccess('Attribute fetched successfully', 200, new AttributeResource($attribute));
    }

    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name'                 => 'required|unique:attributes,name|max:255',
            'value_type'           => 'sometimes|in:options,number,text',
            'is_variant_generator' => 'sometimes|boolean',
            'help_text'            => 'nullable|string',
            'sort_order'           => 'sometimes|integer|min:0',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $attribute = Attribute::create($validator->validated());

        return $this->respondWithSuccess('Attribute created successfully', 201, new AttributeResource($attribute));
    }

    public function update(Request $request, $id)
    {
        $attribute = Attribute::findOrFail($id);

        $validator = Validator::make($request->all(), [
            'name'                 => "sometimes|unique:attributes,name,{$id}|max:255",
            'value_type'           => 'sometimes|in:options,number,text',
            'is_variant_generator' => 'sometimes|boolean',
            'help_text'            => 'nullable|string',
            'sort_order'           => 'sometimes|integer|min:0',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $attribute->update($validator->validated());

        return $this->respondWithSuccess('Attribute updated successfully', 200, new AttributeResource($attribute));
    }

    public function destroy($id)
    {
        $attribute = Attribute::findOrFail($id);
        $attribute->delete();
        return $this->respondWithSuccess('Attribute deleted successfully', 200);
    }

    /**
     * Get all attributes for a subcategory, with their subcategory-specific schema.
     *
     * Response includes:
     *   - value_type        — 'options' | 'number' | 'text'
     *   - is_required       — seller must fill this field
     *   - is_filterable     — this attribute appears in the browse filter panel
     *   - values            — available option values (empty array for number/text types)
     *
     * Both the seller form and the marketplace filter panel should be driven from this endpoint.
     */
    public function getAttributesForSubcategory($subcategoryId)
    {
        $subcategory = Subcategory::findOrFail($subcategoryId);

        $attributes = $subcategory->attributes()
            ->with(['values' => function ($query) use ($subcategory) {
                // For option-type attributes, return the values scoped to this subcategory
                $query->whereHas('subcategories', function ($q) use ($subcategory) {
                    $q->where('subcategory_id', $subcategory->id);
                });
            }])
            ->orderBy('subcategory_attributes.display_order')
            ->orderBy('attributes.sort_order')
            ->orderBy('attributes.name')
            ->get();

        // Map through so the pivot data is included in the resource
        return $this->respondWithSuccess(
            'Attributes fetched successfully',
            200,
            AttributeResource::collection($attributes)
        );
    }

    /**
     * Attach attributes to a subcategory (or update their pivot metadata).
     * Accepts an array of attribute definitions:
     *   [
     *     { attribute_id, is_required, is_filterable, display_order, help_text }
     *   ]
     */
    public function attachToSubcategory(Request $request, $subcategoryId)
    {
        $subcategory = Subcategory::findOrFail($subcategoryId);

        $validator = Validator::make($request->all(), [
            'attributes'                   => 'required|array',
            'attributes.*.attribute_id'    => 'required|integer|exists:attributes,id',
            'attributes.*.is_required'     => 'sometimes|boolean',
            'attributes.*.is_filterable'   => 'sometimes|boolean',
            'attributes.*.display_order'   => 'sometimes|integer|min:0',
            'attributes.*.help_text'       => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $syncData = [];
        foreach ($request->input('attributes') as $item) {
            $syncData[$item['attribute_id']] = [
                'is_required'   => $item['is_required']   ?? false,
                'is_filterable' => $item['is_filterable']  ?? false,
                'display_order' => $item['display_order']  ?? 0,
                'help_text'     => $item['help_text']      ?? null,
            ];
        }

        $subcategory->attributes()->syncWithoutDetaching($syncData);

        $subcategory->load(['attributes.values', 'category']);

        return $this->respondWithSuccess(
            'Attributes attached to subcategory successfully',
            200,
            \App\Http\Resources\SubcategoryResource::make($subcategory)
        );
    }

    /**
     * Validate a set of attribute values against a subcategory's schema.
     */
    public function validateAttributeCombination(Request $request, $subcategoryId)
    {
        $subcategory = Subcategory::findOrFail($subcategoryId);

        $validator = Validator::make($request->all(), [
            'attributes'                   => 'required|array',
            'attributes.*.attribute_id'    => 'required|integer|exists:attributes,id',
            'attributes.*.value_ids'       => 'required_without:attributes.*.custom_value|array',
            'attributes.*.value_ids.*'     => 'integer|exists:attribute_values,id',
            'attributes.*.custom_value'    => 'required_without:attributes.*.value_ids|nullable|string',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $errors = [];
        foreach ($request->input('attributes') as $attributeData) {
            try {
                $attribute = Attribute::findOrFail($attributeData['attribute_id']);

                if ($attribute->acceptsCustomValue()) {
                    if (empty($attributeData['custom_value'])) {
                        $errors[] = ['attribute_id' => $attribute->id, 'error' => "custom_value required for {$attribute->name}"];
                    } elseif ($attribute->value_type === 'number' && !is_numeric($attributeData['custom_value'])) {
                        $errors[] = ['attribute_id' => $attribute->id, 'error' => "{$attribute->name} requires a numeric value"];
                    }
                } else {
                    $attribute->validateValuesForSubcategory($subcategory, $attributeData['value_ids'] ?? []);
                }
            } catch (\InvalidArgumentException $e) {
                $errors[] = ['attribute_id' => $attributeData['attribute_id'], 'error' => $e->getMessage()];
            }
        }

        if (!empty($errors)) {
            return $this->respondWithError('Validation failed', 422, ['validation_errors' => $errors]);
        }

        return $this->respondWithSuccess('Attribute combination is valid', 200);
    }
}
