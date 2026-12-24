<?php

namespace Tests\Feature;

use App\Enums\ComexExamType;
use App\Models\AuditLog;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportComexCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy');

        Schema::connection('legacy')->create('comex_slots', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('date');
            $table->string('type_exam');
            $table->string('total_slots');
            $table->string('no_slots');
            $table->string('publish_status');
            $table->string('acct_date');
            $table->string('examinee_guide');
            $table->string('remarks');
        });

        Schema::connection('legacy')->create('comex_examinees', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('date_exam');
            $table->string('type_exam');
            $table->string('name');
            $table->string('dbirth');
            $table->string('age');
            $table->string('email');
            $table->string('mobileno');
            $table->string('agency');
            $table->string('orno');
            $table->string('date_orno');
            $table->string('action_officer');
            $table->string('app_filepath');
            $table->string('remarks');
        });

        Schema::connection('legacy')->create('comex_examinee_logs', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('examinee_id');
            $table->text('action');
            $table->timestamp('timestamp');
        });
    }

    private function legacy(): Connection
    {
        return DB::connection('legacy');
    }

    public function test_it_imports_a_schedule_its_examinee_and_its_log(): void
    {
        $this->legacy()->table('comex_slots')->insert([
            'id' => 1, 'date' => '2024-03-12', 'type_exam' => 'Professional', 'total_slots' => '27',
            'no_slots' => '0', 'publish_status' => '', 'acct_date' => '', 'examinee_guide' => '', 'remarks' => '',
        ]);
        $this->legacy()->table('comex_examinees')->insert([
            'id' => 100, 'date_exam' => '2024-03-12', 'type_exam' => '', 'name' => 'SANTOS, JUAN',
            'dbirth' => '1999-01-01', 'age' => '25', 'email' => 'juan@example.com', 'mobileno' => '09171234567',
            'agency' => 'CSC', 'orno' => '10000001', 'date_orno' => '2025-06-17', 'action_officer' => 'encoder1',
            'app_filepath' => 'uploads/March 12, 2024/SANTOS_COMEX.pdf', 'remarks' => '',
        ]);
        $this->legacy()->table('comex_examinee_logs')->insert([
            'id' => 1, 'examinee_id' => 100, 'action' => 'Updated OR Number: 10000001 (AO - encoder1)',
            'timestamp' => '2025-06-17 10:00:00',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();

        $schedule = ComexSchedule::where('exam_date', '2024-03-12')->sole();
        $this->assertSame(ComexExamType::Professional, $schedule->exam_type);
        $this->assertSame(27, $schedule->total_slots);
        $this->assertTrue($schedule->published);

        $examinee = ComexExaminee::where('schedule_id', $schedule->id)->sole();
        $this->assertSame('SANTOS, JUAN', $examinee->name);
        $this->assertSame('comex/March 12, 2024/SANTOS_COMEX.pdf', $examinee->file_path);
        $this->assertSame('10000001', $examinee->or_no);

        $log = AuditLog::where('subject_id', $examinee->id)->sole();
        $this->assertSame('comex.examinee.legacy_note', $log->action);
        $this->assertSame('Updated OR Number: 10000001 (AO - encoder1)', $log->after['note']);
    }

    public function test_inactive_publish_status_is_unpublished(): void
    {
        $this->legacy()->table('comex_slots')->insert([
            'id' => 2, 'date' => '2024-04-02', 'type_exam' => 'Subprofessional', 'total_slots' => '27',
            'no_slots' => '0', 'publish_status' => 'Inactive', 'acct_date' => '', 'examinee_guide' => '', 'remarks' => '',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();

        $this->assertFalse(ComexSchedule::sole()->published);
    }

    public function test_a_zero_or_date_becomes_null(): void
    {
        $this->legacy()->table('comex_slots')->insert([
            'id' => 3, 'date' => '2024-05-02', 'type_exam' => 'Professional', 'total_slots' => '27',
            'no_slots' => '0', 'publish_status' => '', 'acct_date' => '', 'examinee_guide' => '', 'remarks' => '',
        ]);
        $this->legacy()->table('comex_examinees')->insert([
            'id' => 200, 'date_exam' => '2024-05-02', 'type_exam' => '', 'name' => 'REYES, ANA',
            'dbirth' => '2000-01-01', 'age' => '24', 'email' => '', 'mobileno' => '', 'agency' => '',
            'orno' => '', 'date_orno' => '0000-00-00', 'action_officer' => '', 'app_filepath' => '', 'remarks' => '',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();

        $examinee = ComexExaminee::sole();
        $this->assertNull($examinee->or_date);
        $this->assertNull($examinee->or_no);
        $this->assertNull($examinee->file_path);
    }

    public function test_an_examinee_with_no_matching_schedule_is_skipped(): void
    {
        $this->legacy()->table('comex_examinees')->insert([
            'id' => 300, 'date_exam' => '2023-09-28', 'type_exam' => '', 'name' => 'OLD, PERSON',
            'dbirth' => '1990-01-01', 'age' => '34', 'email' => '', 'mobileno' => '', 'agency' => '',
            'orno' => '', 'date_orno' => '0000-00-00', 'action_officer' => '', 'app_filepath' => '', 'remarks' => '',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();

        $this->assertSame(0, ComexExaminee::count());
    }

    public function test_a_blank_name_row_is_skipped(): void
    {
        $this->legacy()->table('comex_slots')->insert([
            'id' => 4, 'date' => '2025-04-01', 'type_exam' => 'Professional', 'total_slots' => '27',
            'no_slots' => '0', 'publish_status' => '', 'acct_date' => '', 'examinee_guide' => '', 'remarks' => '',
        ]);
        $this->legacy()->table('comex_examinees')->insert([
            'id' => 400, 'date_exam' => '2025-04-01', 'type_exam' => '', 'name' => '',
            'dbirth' => '', 'age' => '', 'email' => '', 'mobileno' => '', 'agency' => '',
            'orno' => '', 'date_orno' => '0000-00-00', 'action_officer' => '', 'app_filepath' => '', 'remarks' => '',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();

        $this->assertSame(0, ComexExaminee::count());
    }

    public function test_a_blank_date_of_birth_is_skipped_even_with_a_real_name(): void
    {
        $this->legacy()->table('comex_slots')->insert([
            'id' => 7, 'date' => '2025-05-01', 'type_exam' => 'Professional', 'total_slots' => '27',
            'no_slots' => '0', 'publish_status' => '', 'acct_date' => '', 'examinee_guide' => '', 'remarks' => '',
        ]);
        $this->legacy()->table('comex_examinees')->insert([
            'id' => 600, 'date_exam' => '2025-05-01', 'type_exam' => '', 'name' => 'SAMPLE, PEDRO A.',
            'dbirth' => '', 'age' => '', 'email' => '', 'mobileno' => '', 'agency' => '',
            'orno' => '', 'date_orno' => '0000-00-00', 'action_officer' => '', 'app_filepath' => '', 'remarks' => '',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();

        $this->assertSame(0, ComexExaminee::count());
    }

    public function test_a_log_with_no_matching_examinee_is_skipped(): void
    {
        $this->legacy()->table('comex_examinee_logs')->insert([
            'id' => 2, 'examinee_id' => 99999, 'action' => 'orphan log', 'timestamp' => '2025-01-01 00:00:00',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();

        $this->assertSame(0, AuditLog::count());
    }

    public function test_it_is_safe_to_run_twice_without_duplicating_anything(): void
    {
        $this->legacy()->table('comex_slots')->insert([
            'id' => 5, 'date' => '2024-06-01', 'type_exam' => 'Professional', 'total_slots' => '27',
            'no_slots' => '0', 'publish_status' => '', 'acct_date' => '', 'examinee_guide' => '', 'remarks' => '',
        ]);
        $this->legacy()->table('comex_examinees')->insert([
            'id' => 500, 'date_exam' => '2024-06-01', 'type_exam' => '', 'name' => 'DELA CRUZ, PEDRO',
            'dbirth' => '1995-01-01', 'age' => '29', 'email' => '', 'mobileno' => '', 'agency' => '',
            'orno' => '', 'date_orno' => '0000-00-00', 'action_officer' => '', 'app_filepath' => '', 'remarks' => '',
        ]);
        $this->legacy()->table('comex_examinee_logs')->insert([
            'id' => 3, 'examinee_id' => 500, 'action' => 'Filed', 'timestamp' => '2024-06-01 09:00:00',
        ]);

        $this->artisan('eris:import-comex')->assertSuccessful();
        $this->artisan('eris:import-comex')->assertSuccessful();

        $this->assertSame(1, ComexSchedule::count());
        $this->assertSame(1, ComexExaminee::count());
        $this->assertSame(1, AuditLog::count());
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->legacy()->table('comex_slots')->insert([
            'id' => 6, 'date' => '2024-07-01', 'type_exam' => 'Professional', 'total_slots' => '27',
            'no_slots' => '0', 'publish_status' => '', 'acct_date' => '', 'examinee_guide' => '', 'remarks' => '',
        ]);

        $this->artisan('eris:import-comex', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, ComexSchedule::count());
    }
}
