<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('sellers', function (Blueprint $table) {
            if (!Schema::hasColumn('sellers', 'city')) {
                $table->string('city', 120)->nullable()->after('business_address');
            }
            if (!Schema::hasColumn('sellers', 'state')) {
                $table->string('state', 120)->nullable()->after('city');
            }
            if (!Schema::hasColumn('sellers', 'business_category_id')) {
                $table->foreignId('business_category_id')
                    ->nullable()
                    ->after('business_category')
                    ->constrained('categories')
                    ->nullOnDelete();
            }
        });

        // Best-effort backfill for existing sellers whose string business_category matches a Category.
        $categories = DB::table('categories')->select(['id', 'name', 'slug'])->get();
        if ($categories->isNotEmpty()) {
            $byId = $categories->keyBy('id');
            $bySlug = $categories->keyBy(fn ($cat) => Str::lower((string) $cat->slug));
            $byName = $categories->keyBy(fn ($cat) => Str::lower((string) $cat->name));

            DB::table('sellers')
                ->whereNotNull('business_category')
                ->where('business_category', '!=', '')
                ->select(['id', 'business_category'])
                ->orderBy('id')
                ->chunkById(100, function ($sellers) use ($byId, $bySlug, $byName) {
                    foreach ($sellers as $seller) {
                        $raw = trim((string) $seller->business_category);
                        $matched = null;

                        if (ctype_digit($raw)) {
                            $matched = $byId->get((int) $raw);
                        } else {
                            $lower = Str::lower($raw);
                            $matched = $bySlug->get($lower) ?? $byName->get($lower);
                        }

                        if ($matched) {
                            DB::table('sellers')
                                ->where('id', $seller->id)
                                ->update([
                                    'business_category_id' => $matched->id,
                                    'business_category' => $matched->name,
                                ]);
                        }
                    }
                });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('sellers', function (Blueprint $table) {
            if (Schema::hasColumn('sellers', 'business_category_id')) {
                $table->dropConstrainedForeignId('business_category_id');
            }
            $columnsToDrop = array_values(array_filter(['city', 'state'], fn ($col) => Schema::hasColumn('sellers', $col)));
            if (!empty($columnsToDrop)) {
                $table->dropColumn($columnsToDrop);
            }
        });
    }
};
