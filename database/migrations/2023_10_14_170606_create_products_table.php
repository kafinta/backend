<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('products', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('slug')->unique();
            $table->text('description');
            $table->decimal('price', 8, 2);
            $table->foreignId('user_id')->constrained()->onDelete('cascade');
            $table->foreignId('subcategory_id')->constrained()->onDelete('cascade');
            // location_id removed — room tagging is now many-to-many via product_locations
            $table->boolean('is_active')->default(true);
            $table->enum('status', ['draft', 'active', 'paused', 'denied', 'out_of_stock'])->default('draft');
            $table->text('denial_reason')->nullable();
            $table->boolean('is_featured')->default(false);

            // Inventory fields
            $table->integer('stock_quantity')->default(0);
            $table->boolean('manage_stock')->default(true);

            // Discount fields
            $table->enum('discount_type', ['percent', 'fixed'])->nullable();
            $table->decimal('discount_value', 8, 2)->nullable();
            $table->dateTime('discount_start')->nullable();
            $table->dateTime('discount_end')->nullable();

            $table->timestamps();

            $table->index('subcategory_id', 'idx_product_subcategory');
            $table->index('status', 'idx_products_status');
            $table->index('is_featured', 'idx_products_featured');
            $table->index('stock_quantity', 'idx_products_stock');
        });

        // Many-to-many: a product can be tagged to multiple rooms
        Schema::create('product_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->foreignId('location_id')->constrained()->onDelete('cascade');
            $table->timestamps();

            $table->unique(['product_id', 'location_id'], 'uq_product_location');
            $table->index(['product_id', 'location_id'], 'idx_product_locations_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_locations');
        Schema::dropIfExists('products');
    }
};
