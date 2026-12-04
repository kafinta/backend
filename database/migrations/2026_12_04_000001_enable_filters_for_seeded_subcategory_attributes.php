<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const BACKUP_TABLE = 'subcategory_attribute_filterability_backup';

    public function up(): void
    {
        Schema::create(self::BACKUP_TABLE, function (Blueprint $table) {
            $table->unsignedBigInteger('subcategory_attribute_id')->primary();
        });

        DB::table('subcategory_attributes')
            ->where('is_filterable', false)
            ->whereExists(function ($query) {
                $query->selectRaw('1')
                    ->from('subcategory_attribute_values')
                    ->whereColumn('subcategory_attribute_values.subcategory_id', 'subcategory_attributes.subcategory_id')
                    ->whereColumn('subcategory_attribute_values.attribute_id', 'subcategory_attributes.attribute_id');
            })
            ->select('id')
            ->orderBy('id')
            ->chunkById(500, function ($pivots) {
                DB::table(self::BACKUP_TABLE)->insertOrIgnore(
                    $pivots->map(fn ($pivot) => [
                        'subcategory_attribute_id' => $pivot->id,
                    ])->all()
                );
            });

        DB::table('subcategory_attributes')
            ->whereIn('id', DB::table(self::BACKUP_TABLE)->select('subcategory_attribute_id'))
            ->update(['is_filterable' => true]);
    }

    public function down(): void
    {
        DB::table('subcategory_attributes')
            ->whereIn('id', DB::table(self::BACKUP_TABLE)->select('subcategory_attribute_id'))
            ->update(['is_filterable' => false]);

        Schema::dropIfExists(self::BACKUP_TABLE);
    }
};
