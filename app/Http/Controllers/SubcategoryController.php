<?php

namespace App\Http\Controllers;

use App\Models\Subcategory;
use App\Models\Category;
use App\Models\Location;
use App\Models\Attribute;
use App\Models\AttributeValue;
use App\Http\Resources\AttributeResource;
use App\Http\Resources\SubcategoryResource;
use App\Http\Controllers\ImprovedController;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class SubcategoryController extends ImprovedController
{
    /**
     * List subcategories.
     *
     * Accepts:
     *   category_id  — narrows to subcategories within that category (supported)
     *   location_id  — DEPRECATED; has no effect on results. Use GET /products?location_id= instead.
     */
    public function index(Request $request)
    {
        $query        = Subcategory::with(['category']);
        $categoryName = null;
        $meta         = [];

        if ($request->has('category_id')) {
            $query->where('category_id', $request->input('category_id'));
            $category     = Category::find($request->input('category_id'));
            $categoryName = $category ? $category->name : null;
        }

        // location_id on this endpoint is deprecated — it no longer gates results
        if ($request->has('location_id')) {
            $meta['deprecated'] = 'The location_id filter on /subcategories is deprecated and has no effect. '
                . 'To browse products by room, use GET /products?location_id={id} or GET /locations/{id}/products.';
        }

        $subcategories = $query->get();

        $data = [
            'category'      => $categoryName,
            'subcategories' => SubcategoryResource::collection($subcategories),
        ];

        if (!empty($meta)) {
            $data['meta'] = $meta;
        }

        return $this->respondWithSuccess('Subcategories fetched successfully', 200, $data);
    }

    public function show($id)
    {
        try {
            // include locations on show for admin/editorial use
            $subcategory = Subcategory::with(['attributes.values', 'category', 'locations'])->findOrFail($id);
            return $this->respondWithSuccess('Subcategory fetched successfully', 200, new SubcategoryResource($subcategory));
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return $this->respondWithError('Subcategory not found', 404);
        }
    }

    public function showBySlug($slug)
    {
        $subcategory = Subcategory::where('slug', $slug)->with(['attributes.values', 'category', 'locations'])->first();
        if (!$subcategory) {
            return $this->respondWithError('Subcategory not found', 404);
        }
        return $this->respondWithSuccess('Subcategory fetched successfully', 200, new SubcategoryResource($subcategory));
    }

    /**
     * @deprecated The location slug parameter is a no-op.
     *   Use GET /subcategories?category_id= for category filtering,
     *   and GET /products?location_id= for room-based product browsing.
     */
    public function filterByCategoryAndLocation(Request $request)
    {
        $categorySlug = $request->query('category');
        $query        = Subcategory::query()->with(['category']);

        if ($categorySlug) {
            $query->whereHas('category', fn($q) => $q->where('slug', $categorySlug));
        }

        // location slug is intentionally ignored — room is no longer a subcategory gate
        $subcategories = $query->get();

        return $this->respondWithSuccess('Subcategories fetched successfully', 200, [
            'subcategories' => SubcategoryResource::collection($subcategories),
            'meta'          => [
                'deprecated' => 'The location parameter on this endpoint is deprecated and ignored. '
                    . 'Use GET /products?location_id= for room-based browsing.',
            ],
        ]);
    }

    public function store(Request $request)
    {
        try {
            $validatedData = $request->validate([
                'name'       => 'required|string|unique:subcategories|max:255',
                'image_path' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'category_id'=> 'required|exists:categories,id',
            ]);
        } catch (\Illuminate\Validation\ValidationException $validator) {
            return $this->validationFailedResponse($validator);
        }

        if ($request->hasFile('image_path')) {
            $image     = $request->file('image_path');
            $imageName = time() . '_' . uniqid() . '.' . $image->getClientOriginalExtension();
            $path      = $image->storeAs('subcategories', $imageName, 'public');

            if (!$path) {
                return $this->respondWithError('Image upload failed', 500);
            }

            $validatedData['image_path'] = '/storage/subcategories/' . $imageName;
        }

        $subcategory = Subcategory::create($validatedData);

        // locations attachment is still supported as editorial metadata
        if ($request->has('locations')) {
            $subcategory->locations()->attach($request->input('locations'));
        }

        return $this->respondWithSuccess(
            'Subcategory created successfully',
            201,
            new SubcategoryResource($subcategory->load(['category', 'locations']))
        );
    }

    public function update(Request $request, $id)
    {
        $subcategory = Subcategory::findOrFail($id);

        try {
            $validatedData = $request->validate([
                'name'        => 'sometimes|string|unique:subcategories,name,' . $subcategory->id . '|max:255',
                'image_path'  => 'sometimes|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
                'category_id' => 'sometimes|exists:categories,id',
                'locations'   => 'sometimes|array',
                'locations.*' => 'integer|exists:locations,id',
            ]);
        } catch (\Illuminate\Validation\ValidationException $validator) {
            return $this->validationFailedResponse($validator);
        }

        if ($request->hasFile('image_path')) {
            if ($subcategory->image_path) {
                $oldImagePath = public_path($subcategory->image_path);
                if (file_exists($oldImagePath)) {
                    unlink($oldImagePath);
                }
            }

            $image     = $request->file('image_path');
            $imageName = time() . '_' . uniqid() . '.' . $image->getClientOriginalExtension();
            $validatedData['image_path'] = '/storage/subcategories/' . $imageName;
            $image->storeAs('subcategories', $imageName, 'public');
        }

        $subcategory->update($validatedData);

        if ($request->has('locations')) {
            $subcategory->locations()->sync($request->input('locations'));
        }

        return $this->respondWithSuccess(
            'Subcategory updated successfully',
            200,
            new SubcategoryResource($subcategory->load(['category', 'locations']))
        );
    }

    public function destroy($id)
    {
        $subcategory = Subcategory::findOrFail($id);

        if ($subcategory->image_path) {
            $oldImagePath = public_path($subcategory->image_path);
            if (file_exists($oldImagePath)) {
                unlink($oldImagePath);
            }
        }

        $subcategory->delete();
        return $this->respondWithSuccess('Subcategory deleted successfully', 200);
    }

    protected function validationFailedResponse($validator)
    {
        return $this->respondWithError($validator->errors(), 422);
    }
}
