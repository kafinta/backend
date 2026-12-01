<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shipping_rates', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();          // machine key, e.g. 'standard'
            $table->string('name');                   // display name
            $table->text('description')->nullable();
            $table->decimal('price', 10, 2);          // shipping cost in base currency
            // Free shipping threshold: null = never free, 0 = always free
            $table->decimal('free_above', 10, 2)->nullable();
            $table->integer('min_days')->nullable();  // estimated delivery window
            $table->integer('max_days')->nullable();
            $table->boolean('is_active')->default(true);
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shipping_rates');
    }
};
