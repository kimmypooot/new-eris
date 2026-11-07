<?php

namespace Tests\Concerns;

use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A small legacy HGE database (hge_masterlist) in memory, with the tables and
 * columns the importer reads and a few rows to import.
 */
trait BuildsLegacyHgeDatabase
{
    private Connection $legacy;

    private function openLegacyDatabase(): void
    {
        config(['database.connections.legacy_test' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '', 'foreign_key_constraints' => false]]);
        $this->legacy = DB::connection('legacy_test');
        $this->buildLegacyDatabase();
    }

    private function buildLegacyDatabase(): void
    {
        $schema = Schema::connection('legacy_test');

        $make = fn (string $table, array $columns) => $schema->create($table, function (Blueprint $t) use ($columns) {
            foreach ($columns as $column) {
                $column === 'id' ? $t->integer('id')->primary() : $t->text($column)->nullable();
            }
        });

        $make('users', ['id', 'username', 'email']);
        $make('schools', ['id', 'school_name', 'address', 'campus', 'status', 'created_at', 'updated_at']);
        $make('latin_honor_uploads', ['id', 'school_id', 'school_year', 'original_filename', 'stored_filename', 'file_size', 'file_hash', 'uploaded_by', 'upload_number', 'extraction_status', 'records_extracted', 'total_pages', 'extracted_through_page', 'uploaded_at', 'updated_at']);
        $make('latin_honor_graduates', ['id', 'upload_id', 'school_id', 'graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year', 'source', 'created_at', 'updated_at']);
        $make('graduate_applications', ['id', 'graduate_id', 'applied_by', 'application_date', 'approved_at', 'approved_by', 'created_at']);
        $make('extraction_review_drafts', ['id', 'upload_id', 'rows_json', 'saved_by', 'created_at', 'updated_at']);
        $make('graduate_recycle_bin', ['id', 'original_id', 'upload_id', 'school_id', 'graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year', 'source', 'original_created_at', 'deleted_by', 'deleted_at', 'deleted_reason', 'deleted_via']);
        $make('recycle_bin_items', ['id', 'item_type', 'original_id', 'label', 'details', 'payload', 'bin_file', 'deleted_by', 'deleted_at', 'deleted_reason']);
        $make('bulk_hge_review_items', ['id', 'person_key', 'last_name', 'first_name', 'mi', 'middle_name', 'ext_name', 'application_date', 'reason', 'candidate_ids', 'source_filename', 'file_row', 'status', 'created_by', 'created_at', 'resolved_by', 'resolved_at', 'resolved_graduate_id']);
        $make('graduate_duplicate_findings', ['id', 'original_graduate_id', 'upload_id', 'duplicate_name', 'school', 'course', 'latin_honor', 'graduation_year', 'graduation_date', 'source_filename', 'confirmed_by', 'found_at']);
        $make('ocr_course_keywords', ['id', 'keyword', 'created_by', 'created_at']);
        $schema->create('app_settings', function (Blueprint $t) {
            $t->string('setting_key')->primary();
            $t->text('setting_value')->nullable();
            $t->integer('updated_by')->nullable();
            $t->text('updated_at')->nullable();
        });
        $make('activity_log', ['id', 'user_id', 'action', 'details', 'created_at']);

        $at = '2026-09-01 08:00:00';
        $this->legacy->table('users')->insert([
            ['id' => 1, 'username' => 'admin', 'email' => 'admin@hge.local'],
            ['id' => 34, 'username' => 'LFOI', 'email' => 'cscro.lfo1@csc.gov.ph'],
        ]);
        $this->legacy->table('schools')->insert(['id' => 5, 'school_name' => 'SAMPLE UNIVERSITY', 'address' => 'Tacloban', 'campus' => '', 'status' => 'active', 'created_at' => $at, 'updated_at' => $at]);
        $this->legacy->table('latin_honor_uploads')->insert(['id' => 3, 'school_id' => 5, 'school_year' => '2025', 'original_filename' => 'list.pdf', 'stored_filename' => 'SCHOOL_2025_1.pdf', 'file_size' => 1000, 'file_hash' => str_repeat('a', 64), 'uploaded_by' => 34, 'upload_number' => 1, 'extraction_status' => 'reviewed', 'records_extracted' => 2, 'total_pages' => 1, 'extracted_through_page' => 1, 'uploaded_at' => $at, 'updated_at' => $at]);

        foreach ([7 => 'DELA CRUZ, JUAN', 8 => 'SANTOS, MARIA'] as $id => $name) {
            $this->legacy->table('latin_honor_graduates')->insert(['id' => $id, 'upload_id' => 3, 'school_id' => 5, 'graduate_name' => $name, 'course' => 'BSIT', 'latin_honor' => 'CUM LAUDE', 'graduation_date' => '2025-05-30', 'graduation_year' => 2025, 'source' => 'ai', 'created_at' => $at, 'updated_at' => $at]);
        }

        $this->legacy->table('graduate_applications')->insert(['id' => 1, 'graduate_id' => 7, 'applied_by' => 34, 'application_date' => '2026-01-10', 'approved_at' => null, 'approved_by' => null, 'created_at' => $at]);
        $this->legacy->table('app_settings')->insert([
            ['setting_key' => 'gemini_api_key', 'setting_value' => 'x', 'updated_by' => 1, 'updated_at' => $at],
            ['setting_key' => 'ai_api_key_5', 'setting_value' => 'y', 'updated_by' => 1, 'updated_at' => $at],
            ['setting_key' => 'ai_key_expiry_1', 'setting_value' => '2027-01-01', 'updated_by' => 1, 'updated_at' => $at],
        ]);
        $this->legacy->table('activity_log')->insert([
            ['id' => 1, 'user_id' => 34, 'action' => 'pdf_upload', 'details' => 'Uploaded list', 'created_at' => $at],
            ['id' => 2, 'user_id' => 1, 'action' => 'login', 'details' => null, 'created_at' => $at],
        ]);
    }
}
