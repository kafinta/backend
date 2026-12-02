<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('product_attributes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            $table->foreignId('attribute_id')->constrained()->onDelete('cascade');
            $table->timestamps();

            $table->unique(['product_id', 'attribute_id']);
        });

        Schema::create('product_attribute_values', function (Blueprint $table) {
            $table->id();
            $table->foreignId('product_id')->constrained()->onDelete('cascade');
            // attribute_id stored directly — needed for custom_value rows where attribute_value_id is null
            $table->foreignId('attribute_id')->nullable()->constrained()->onDelete('cascade');
            // nullable: not used when value_type is 'number' or 'text'
            $table->foreignId('attribute_value_id')->nullable()->constrained()->onDelete('cascade');
            // stores the raw value for number/text attributes
            $table->string('custom_value')->nullable();
            $table->timestamps();

            // A product may only have one value per attribute
            $table->unique(['product_id', 'attribute_id'], 'uq_product_attribute');
            // Keep original unique for option-type rows (backward compat)
            $table->unique(['product_id', 'attribute_value_id'], 'uq_product_attribute_value');

            $table->index(['product_id', 'attribute_id'], 'idx_product_attribute_values_lookup');
            $table->index('attribute_id', 'idx_pav_attribute_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('product_attribute_values');
        Schema::dropIfExists('product_attributes');
    }
};
