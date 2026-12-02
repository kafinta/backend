<?php

namespace App\Services;

use App\Models\Product;
use App\Models\Attribute;
use App\Models\Subcategory;
use App\Models\AttributeValue;
use Illuminate\Support\Facades\DB;
use App\Http\Resources\AttributeResource;
use Illuminate\Support\Facades\Log;

use App\Events\Product\AttributeAdded;
use App\Events\Product\AttributeUpdated;
use App\Events\Product\AttributeRemoved;
use App\Events\Product\ValidationFailed;

class ProductAttributeService
{
    // ===== PUBLIC API =====

    /**
     * Handle attribute updates for a product.
     *
     * Each entry in $changes may use one of three keys:
     *   'add'     => [['attribute_id'=>1, 'value_id'=>2], ...]         (options type)
     *   'add'     => [['attribute_id'=>1, 'custom_value'=>'220cm'], ...]  (number/text type)
     *   'update'  => same shape as add
     *   'remove'  => [['attribute_id'=>5], ...]
     *   'replace' => complete replacement, same shape as add
     */
    public function handleAttributeUpdate(Product $product, array $changes): void
    {
        try {
            DB::beginTransaction();

            $subcategoryChanged = $product->wasChanged('subcategory_id');

            if ($subcategoryChanged) {
                $this->handleSubcategoryChangeUpdate($product, $changes);
            } else {
                $this->handleNormalUpdate($product, $changes);
            }

            $this->validateRequiredAttributes($product);
            $this->handleVariantGeneration($product);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error updating product attributes', [
                'product_id' => $product->id,
                'error'      => $e->getMessage(),
                'trace'      => $e->getTraceAsString(),
            ]);
            throw $e;
        }
    }

    public function syncProductAttributes(Product $product)
    {
        return DB::transaction(fn() => $product->syncAttributesFromSubcategory());
    }

    public function updateAttributeValues(Product $product, array $attributeValues)
    {
        return DB::transaction(fn() => $product->setAttributeValues($attributeValues));
    }

    public function attachAttributeValues(Product $product, array $attributes): void
    {
        try {
            DB::beginTransaction();

            $validatedAttributes = $this->validateAttributeValues($attributes, $product->subcategory);
            $existingMap         = $this->buildExistingAttributeMap($product);

            foreach ($validatedAttributes as $attribute) {
                $this->upsertAttributeValue($product, $attribute, $existingMap);
            }

            $this->validateRequiredAttributes($product);
            $this->handleVariantGeneration($product);

            DB::commit();
        } catch (\Exception $e) {
            DB::rollBack();
            Log::error('Error attaching product attributes', [
                'product_id' => $product->id,
                'error'      => $e->getMessage(),
            ]);
            throw $e;
        }
    }

    // ===== INTERNAL HELPERS =====

    private function handleSubcategoryChangeUpdate(Product $product, array $changes): void
    {
        $existingValues         = $product->attributeValues()->with('attribute')->get();
        $newSubcategoryAttrIds  = $product->subcategory->attributes()->pluck('attributes.id')->toArray();

        // Keep values whose attribute is still valid in the new subcategory
        $valuesToKeep = $existingValues->filter(
            fn($v) => in_array($v->attribute_id, $newSubcategoryAttrIds)
        );

        $product->attributeValues()->detach();

        foreach ($valuesToKeep as $value) {
            $this->attachValueRow($product, $value->id, $value->attribute_id, null);
        }

        if (isset($changes['add'])) {
            $this->validateAttributeValues($changes['add'], $product->subcategory);
            $existingMap = $this->buildExistingAttributeMap($product);
            foreach ($changes['add'] as $item) {
                $this->upsertAttributeValue($product, $item, $existingMap);
            }
        }
    }

    private function handleNormalUpdate(Product $product, array $changes): void
    {
        $existingMap = $this->buildExistingAttributeMap($product);

        $toProcess = array_merge($changes['update'] ?? [], $changes['add'] ?? []);

        if (!empty($toProcess)) {
            $this->validateAttributeValues($toProcess, $product->subcategory);
            foreach ($toProcess as $item) {
                $this->upsertAttributeValue($product, $item, $existingMap);
            }
        }

        if (isset($changes['remove'])) {
            foreach ($changes['remove'] as $remove) {
                $this->removeAttribute($product, $remove['attribute_id']);
            }
        }

        if (isset($changes['replace'])) {
            $this->validateAttributeValues($changes['replace'], $product->subcategory);
            $product->attributeValues()->detach();
            foreach ($changes['replace'] as $item) {
                $emptyMap = [];
                $this->upsertAttributeValue($product, $item, $emptyMap);
            }
        }
    }

    /**
     * Insert or update a single attribute value row on the product.
     * Handles both options (value_id) and custom-value (number/text) paths.
     */
    private function upsertAttributeValue(Product $product, array $item, array &$existingMap): void
    {
        $attributeId  = $item['attribute_id'];
        $valueId      = $item['value_id'] ?? null;
        $customValue  = $item['custom_value'] ?? null;

        $isUpdate = isset($existingMap[$attributeId]);

        if ($isUpdate) {
            // Remove the old row for this attribute (we re-insert below)
            DB::table('product_attribute_values')
                ->where('product_id', $product->id)
                ->where('attribute_id', $attributeId)
                ->delete();
        }

        $this->attachValueRow($product, $valueId, $attributeId, $customValue);

        // Update map so subsequent calls in the same loop know this attribute is now set
        $existingMap[$attributeId] = $valueId ?? $customValue;

        $logContext = ['product_id' => $product->id, 'attribute_id' => $attributeId];
        if ($valueId)      $logContext['value_id']     = $valueId;
        if ($customValue)  $logContext['custom_value']  = $customValue;
        Log::info($isUpdate ? 'Updated attribute value' : 'Added attribute value', $logContext);
    }

    /**
     * Write the pivot row directly — handles nullable attribute_value_id for custom-value rows.
     */
    private function attachValueRow(Product $product, ?int $valueId, int $attributeId, ?string $customValue): void
    {
        DB::table('product_attribute_values')->insert([
            'product_id'          => $product->id,
            'attribute_id'        => $attributeId,
            'attribute_value_id'  => $valueId,
            'custom_value'        => $customValue,
            'created_at'          => now(),
            'updated_at'          => now(),
        ]);
    }

    private function removeAttribute(Product $product, int $attributeId): void
    {
        // Block removal of required attributes
        $attribute = $product->subcategory->attributes()
            ->where('attributes.id', $attributeId)
            ->wherePivot('is_required', true)
            ->first();

        if ($attribute) {
            throw new \InvalidArgumentException("Cannot remove required attribute: {$attribute->name}");
        }

        DB::table('product_attribute_values')
            ->where('product_id', $product->id)
            ->where('attribute_id', $attributeId)
            ->delete();

        Log::info('Removed attribute', ['product_id' => $product->id, 'attribute_id' => $attributeId]);
    }

    private function buildExistingAttributeMap(Product $product): array
    {
        return DB::table('product_attribute_values')
            ->where('product_id', $product->id)
            ->pluck('attribute_value_id', 'attribute_id')
            ->toArray();
    }

    // ===== VALIDATION =====

    /**
     * Validate a list of attribute items against the subcategory schema.
     *
     * Each item must contain:
     *   - attribute_id (int, required)
     *   - value_id (int)        — for 'options' type attributes
     *   - custom_value (string) — for 'number' or 'text' type attributes
     *
     * Returns the validated array.
     */
    protected function validateAttributeValues(array $attributes, Subcategory $subcategory): array
    {
        $subcategoryAttributeIds = $subcategory->attributes()->pluck('attributes.id')->toArray();

        if (empty($subcategoryAttributeIds)) {
            throw new \InvalidArgumentException(
                'No attributes found for subcategory ID: ' . $subcategory->id
            );
        }

        // Build allowed option-value IDs keyed by attribute_id
        $allowedValues = $subcategory->attributes()
            ->select('attributes.*')
            ->with(['values' => fn($q) => $q->select('attribute_values.*')])
            ->get()
            ->mapWithKeys(fn($attr) => [$attr->id => $attr->values->pluck('id')->toArray()])
            ->toArray();

        $usedAttributes = [];

        foreach ($attributes as $item) {
            if (!isset($item['attribute_id'])) {
                throw new \InvalidArgumentException('Each attribute item must contain attribute_id');
            }

            $attributeId = $item['attribute_id'];
            $valueId     = $item['value_id'] ?? null;
            $customValue = $item['custom_value'] ?? null;

            if (in_array($attributeId, $usedAttributes)) {
                throw new \InvalidArgumentException(
                    "Duplicate attribute ID: {$attributeId}. Only one value per attribute is allowed."
                );
            }

            if (!in_array($attributeId, $subcategoryAttributeIds)) {
                throw new \InvalidArgumentException(
                    "Attribute ID {$attributeId} does not belong to subcategory ID {$subcategory->id}"
                );
            }

            // Load the attribute to check its value_type
            $attribute = Attribute::find($attributeId);

            if ($attribute && $attribute->acceptsCustomValue()) {
                // number/text path: custom_value is required, value_id must be absent
                if ($customValue === null || $customValue === '') {
                    throw new \InvalidArgumentException(
                        "Attribute '{$attribute->name}' (type: {$attribute->value_type}) requires a custom_value string."
                    );
                }
                if ($attribute->value_type === 'number' && !is_numeric($customValue)) {
                    throw new \InvalidArgumentException(
                        "Attribute '{$attribute->name}' requires a numeric custom_value. Got: '{$customValue}'"
                    );
                }
            } else {
                // options path: value_id is required and must be valid for this subcategory
                if ($valueId === null) {
                    throw new \InvalidArgumentException(
                        "Attribute ID {$attributeId} requires a value_id."
                    );
                }

                if (!isset($allowedValues[$attributeId]) || !in_array($valueId, $allowedValues[$attributeId])) {
                    throw new \InvalidArgumentException(
                        "Invalid value_id {$valueId} for attribute ID {$attributeId} in subcategory '{$subcategory->name}'"
                    );
                }
            }

            $usedAttributes[] = $attributeId;
        }

        return $attributes;
    }

    protected function validateRequiredAttributes(Product $product): void
    {
        $requiredAttributes = $product->subcategory->attributes()
            ->wherePivot('is_required', true)
            ->get();

        $missingAttributes = $requiredAttributes->filter(function ($attribute) use ($product) {
            return !DB::table('product_attribute_values')
                ->where('product_id', $product->id)
                ->where('attribute_id', $attribute->id)
                ->exists();
        });

        if ($missingAttributes->isNotEmpty()) {
            throw new \InvalidArgumentException(
                'Missing required attributes: ' . $missingAttributes->pluck('name')->implode(', ')
            );
        }
    }

    // ===== VARIANT GENERATION =====

    protected function handleVariantGeneration(Product $product): void
    {
        $variantAttributes = DB::table('product_attribute_values as pav')
            ->join('attributes as a', 'a.id', '=', 'pav.attribute_id')
            ->where('pav.product_id', $product->id)
            ->where('a.is_variant_generator', true)
            ->get()
            ->groupBy('attribute_id');

        if ($variantAttributes->isEmpty()) return;

        $product->variants()->delete();

        $combinations = $this->generateAttributeCombinations($variantAttributes);
        foreach ($combinations as $combination) {
            $product->variants()->create([
                'name'  => $this->generateVariantName($combination),
                'price' => $product->price,
            ]);
        }
    }

    protected function generateAttributeCombinations($groupedAttributes): array
    {
        $result = [[]];
        foreach ($groupedAttributes as $attributeId => $values) {
            $temp = [];
            foreach ($result as $existing) {
                foreach ($values as $value) {
                    $temp[] = array_merge($existing, [$attributeId => $value]);
                }
            }
            $result = $temp;
        }
        return $result;
    }

    protected function generateVariantName(array $combination): string
    {
        return collect($combination)->map(fn($v) => $v->name ?? $v->custom_value ?? '')->implode(' - ');
    }

    // ===== FINDER HELPERS =====

    protected function findAttributeById(int $attributeId, Subcategory $subcategory)
    {
        $attribute = $subcategory->attributes()
            ->where('attributes.id', $attributeId)
            ->select('attributes.*')
            ->first();

        if (!$attribute) {
            throw new \InvalidArgumentException("Invalid attribute ID: {$attributeId}");
        }

        return $attribute;
    }

    protected function findAttributeValueById(int $valueId, $attribute, Subcategory $subcategory)
    {
        $value = $attribute->values()
            ->whereHas('subcategories', fn($q) => $q->where('subcategories.id', $subcategory->id))
            ->where('id', $valueId)
            ->first();

        if (!$value) {
            throw new \InvalidArgumentException(
                "Invalid value ID '{$valueId}' for attribute {$attribute->name}"
            );
        }

        return $value;
    }
}
