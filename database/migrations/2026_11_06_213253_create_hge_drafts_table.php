<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A review in progress, saved so it can be resumed later: the staged rows
     * of one upload as JSON.
     */
    public function up(): void
    {
        Schema::create('hge_drafts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('upload_id')->unique()->constrained('hge_uploads')->cascadeOnDelete();
            $table->longText('rows');
            $table->foreignId('saved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('hge_drafts');
    }
};
