<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A graduate holding a Latin Honor, as read from an uploaded list and
     * confirmed by a person. `graduation_year` follows `graduation_date`.
     */
    public function up(): void
    {
        Schema::create('hge_graduates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('upload_id')->constrained('hge_uploads');
            $table->foreignId('school_id')->constrained('hge_schools');
            $table->string('graduate_name');
            $table->string('course')->default('');
            $table->string('latin_honor', 20)->index();
            $table->date('graduation_date')->nullable();
            $table->unsignedSmallInteger('graduation_year')->index();
            $table->string('source', 8)->nullable();
            $table->timestamps();
        });

        // Name search uses MySQL FULLTEXT; the in-memory test database has none.
        if (in_array(DB::getDriverName(), ['mysql', 'mariadb'], true)) {
            Schema::table('hge_graduates', fn (Blueprint $table) => $table->fullText('graduate_name'));
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_graduates');
    }
};
