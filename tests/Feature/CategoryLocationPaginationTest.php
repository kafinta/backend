<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Location;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CategoryLocationPaginationTest extends TestCase
{
    use RefreshDatabase;

    public function test_indexes_remain_unpaginated_by_default_and_paginate_on_request(): void
    {
        foreach (['Living', 'Bedroom', 'Kitchen'] as $name) {
            Category::create(['name' => $name]);
            Location::create(['name' => $name]);
        }

        $this->getJson('/api/categories')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonMissingPath('data.pagination');

        $this->getJson('/api/locations')
            ->assertOk()
            ->assertJsonCount(3, 'data')
            ->assertJsonMissingPath('data.pagination');

        $this->getJson('/api/categories?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.categories')
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.per_page', 2)
            ->assertJsonPath('data.pagination.total', 3);

        $this->getJson('/api/locations?per_page=2&page=2')
            ->assertOk()
            ->assertJsonCount(1, 'data.locations')
            ->assertJsonPath('data.pagination.current_page', 2)
            ->assertJsonPath('data.pagination.per_page', 2)
            ->assertJsonPath('data.pagination.total', 3);
    }

    public function test_indexes_reject_invalid_pagination_parameters(): void
    {
        $this->getJson('/api/categories?per_page=0')
            ->assertStatus(422)
            ->assertJsonStructure(['message' => ['per_page']]);

        $this->getJson('/api/locations?page=0')
            ->assertStatus(422)
            ->assertJsonStructure(['message' => ['page']]);
    }
}
