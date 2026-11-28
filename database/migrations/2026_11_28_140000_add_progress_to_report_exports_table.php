<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('report_exports', function (Blueprint $table) {
            $table->unsignedInteger('processed_rows')->default(0)->after('row_count');
            $table->unsignedInteger('total_rows')->nullable()->after('processed_rows');
        });
    }

    public function down(): void
    {
        Schema::table('report_exports', function (Blueprint $table) {
            $table->dropColumn(['processed_rows', 'total_rows']);
        });
    }
};
