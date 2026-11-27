<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('attributes', function (Blueprint $table) {
            $table->id();
            $table->string('name')->unique();
            $table->string('slug')->unique();
            $table->enum('value_type', ['options', 'number', 'text'])->default('options');
            $table->boolean('is_variant_generator')->default(false);
            $table->text('help_text')->nullable();
            $table->integer('sort_order')->default(0);
            $table->timestamps();

            $table->index('is_variant_generator', 'idx_attributes_variant_generator');
            $table->index('value_type', 'idx_attributes_value_type');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('attributes');
    }
};
