<?php

namespace App\Http\Controllers;
use App\Http\Controllers\Controller;
use App\Http\Controllers\ImprovedController;
use App\Http\Resources\LocationResource;
use App\Models\Location;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class LocationController extends ImprovedController
{
    public function index(Request $request) {
        $validator = Validator::make($request->all(), [
            'per_page' => 'sometimes|integer|min:1|max:100',
            'page' => 'sometimes|integer|min:1',
        ]);

        if ($validator->fails()) {
            return $this->respondWithError($validator->errors(), 422);
        }

        $query = Location::query();
        if ($request->hasAny(['per_page', 'page'])) {
            $locations = $query->paginate($request->input('per_page', 15));

            return $this->respondWithSuccess('Locations Fetched Successfully', 200, [
                'locations' => LocationResource::collection($locations->items()),
                'pagination' => [
                    'current_page' => $locations->currentPage(),
                    'last_page' => $locations->lastPage(),
                    'per_page' => $locations->perPage(),
                    'total' => $locations->total(),
                    'has_more_pages' => $locations->hasMorePages(),
                ],
            ]);
        }

        $locations = $query->get();
        return $this->respondWithSuccess("Locations Fetched Successfully", 200, LocationResource::collection($locations));
    }

    public function show($id)
    {
        $location = Location::findOrFail($id);
        return $this->respondWithSuccess("Location Fetched Successfully", 200, new LocationResource($location));
    }

    public function showBySlug($slug)
    {
        $location = Location::where('slug', $slug)->first();
        if (!$location) {
            return $this->respondWithError('Location not found', 404);
        }
        return $this->respondWithSuccess('Location fetched successfully', 200, new LocationResource($location));
    }

    public function store(Request $request)
    {
        try {
            $validatedData = $request->validate([
                'name' => 'required|string|unique:locations|max:255',
                'image_path' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            ]);
        } catch (\Illuminate\Validation\ValidationException $validator) {
            return $this->validationFailedResponse($validator);
        }

        if ($request->hasFile('image_path')) {
            $image = $request->file('image_path');
            $imageName = time() . '_' . uniqid() . '_' . $image->getClientOriginalExtension();
            $path = $image->storeAs('locations', $imageName, 'public');

            if (!$path) {
                return $this->respondWithError('Image upload failed', 500);
            }

            $validatedData['image_path'] = '/storage/locations/' . $imageName;
        }
        $location = Location::create($validatedData);
        return $this->respondWithSuccess('Location created successfully', 201, new LocationResource($location));
    }

    public function update(Request $request, $id)
    {
        $location = Location::find($id);
        if (!$location) {
            return $this->respondWithError('Location not found', 404);
        }

        try {
            $validatedData = $request->validate([
                'name' => 'sometimes|string|unique:locations,name,'.$id.'|max:255',
                'image_path' => 'nullable|image|mimes:jpeg,png,jpg,gif,svg|max:2048',
            ]);
        } catch (\Illuminate\Validation\ValidationException $validator) {
            return $this->validationFailedResponse($validator);
        }

        // Handle image upload if a new image is provided
        if ($request->hasFile('image_path')) {
            // Delete the old image if it exists
            if ($location->image_path) {
                $oldImagePath = public_path('storage/locations/' . basename($location->image_path));
                if (file_exists($oldImagePath)) {
                    unlink($oldImagePath);
                }
            }

            // Store the new image
            $image = $request->file('image_path');
            $imageName = time() . '_' . uniqid() . '_' . $image->getClientOriginalExtension();
            $path = $image->storeAs('locations', $imageName, 'public');
            $validatedData['image_path'] = '/storage/locations/' . $imageName;
        }

        $location->update($validatedData);
        return $this->respondWithSuccess('Location updated successfully', 200, new LocationResource($location));
    }

    public function destroy($id)
    {
        $location = Location::find($id);
        if (!$location) {
            return $this->respondWithError('Location not found', 404);
        }

        // Delete the associated image if it exists
        if ($location->image_path) {
            // Get the full path of the image
            $oldImagePath = public_path('storage/locations/' . basename($location->image_path));
            if (file_exists($oldImagePath)) {
                unlink($oldImagePath);
            }
        }

        $location->delete();
        return $this->respondWithSuccess('Location deleted successfully', 200);
    }



    /**
     * Return the categories that have at least one active product tagged to this location,
     * along with a product count per category. Used to build grouped room pages.
     *
     * GET /locations/{id}/categories
     */
    public function categoriesForLocation($id)
    {
        $location = \App\Models\Location::find($id);
        if (!$location) {
            return $this->respondWithError('Location not found', 404);
        }

        $countsByCategory = \App\Models\Product::query()
            ->join('subcategories', 'products.subcategory_id', '=', 'subcategories.id')
            ->join('product_locations', 'products.id', '=', 'product_locations.product_id')
            ->where('products.status', 'active')
            ->where('product_locations.location_id', $id)
            ->selectRaw('subcategories.category_id, COUNT(DISTINCT products.id) as product_count')
            ->groupBy('subcategories.category_id')
            ->pluck('product_count', 'subcategories.category_id');

        $categories = \App\Models\Category::select('id', 'name', 'slug', 'image_path')
            ->whereIn('id', $countsByCategory->keys())
            ->orderBy('name')
            ->get()
            ->map(fn ($category) => [
                'id'            => $category->id,
                'name'          => $category->name,
                'slug'          => $category->slug,
                'image_path'    => $category->image_path,
                'product_count' => (int) ($countsByCategory[$category->id] ?? 0),
            ])
            ->values();

        return $this->respondWithSuccess(
            'Categories for location retrieved successfully',
            200,
            [
                'location'   => [
                    'id'         => $location->id,
                    'name'       => $location->name,
                    'slug'       => $location->slug,
                    'image_path' => $location->image_path,
                ],
                'categories' => $categories,
            ]
        );
    }

    protected function validationFailedResponse($validator)
    {
        return $this->respondWithError($validator->errors(), 422, );
    }
}