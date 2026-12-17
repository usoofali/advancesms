<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('academic_terms', 'school_fee')) {
            Schema::table('academic_terms', function (Blueprint $table) {
                $table->dropColumn('school_fee');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (! Schema::hasColumn('academic_terms', 'school_fee')) {
            Schema::table('academic_terms', function (Blueprint $table) {
                $table->decimal('school_fee', 12, 2)->nullable()->after('end_date');
            });
        }
    }
};
