<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A review removes rows with a reason each. The reasons are kept with the
     * draft so a review that is resumed later still records why a row was
     * removed when it is finally saved.
     */
    public function up(): void
    {
        Schema::table('hge_drafts', function (Blueprint $table) {
            $table->json('removals')->nullable()->after('rows');
        });
    }

    public function down(): void
    {
        Schema::table('hge_drafts', function (Blueprint $table) {
            $table->dropColumn('removals');
        });
    }
};
