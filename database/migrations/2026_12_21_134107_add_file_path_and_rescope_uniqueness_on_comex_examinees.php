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
        Schema::table('comex_examinees', function (Blueprint $table) {
            $table->string('file_path')->nullable()->after('action_officer');
            $table->dropUnique(['name', 'date_birth']);
            $table->unique(['schedule_id', 'name', 'date_birth']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('comex_examinees', function (Blueprint $table) {
            $table->dropUnique(['schedule_id', 'name', 'date_birth']);
            $table->unique(['name', 'date_birth']);
            $table->dropColumn('file_path');
        });
    }
};
