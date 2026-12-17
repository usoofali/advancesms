<?php

use App\Enums\EducationalStage;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('educational_stages', function (Blueprint $table) {
            $table->id();
            $table->string('name', 100);
            $table->string('slug', 50)->unique();
            $table->decimal('school_fee', 12, 2)->nullable();
            $table->unsignedInteger('sort_order')->default(1);
            $table->timestamps();
        });

        $now = now();
        $sortOrder = 1;
        $insertedSlugs = [];

        foreach (EducationalStage::cases() as $stage) {
            DB::table('educational_stages')->insert([
                'name' => $stage->label(),
                'slug' => $stage->value,
                'school_fee' => null,
                'sort_order' => $sortOrder++,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $insertedSlugs[] = $stage->value;
        }

        if (Schema::hasTable('classes')) {
            $existingClassStages = DB::table('classes')
                ->whereNotNull('stage')
                ->distinct()
                ->pluck('stage');

            foreach ($existingClassStages as $slug) {
                $slugStr = trim((string) $slug);
                if ($slugStr !== '' && ! in_array($slugStr, $insertedSlugs, true)) {
                    DB::table('educational_stages')->insert([
                        'name' => EducationalStage::formatLabel($slugStr),
                        'slug' => $slugStr,
                        'school_fee' => null,
                        'sort_order' => $sortOrder++,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ]);
                    $insertedSlugs[] = $slugStr;
                }
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('educational_stages');
    }
};
