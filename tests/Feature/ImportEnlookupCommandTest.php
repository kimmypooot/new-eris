<?php

namespace Tests\Feature;

use App\Models\EnlookupExaminee;
use App\Models\EnlookupImportLog;
use App\Models\EnlookupSchedule;
use App\Models\User;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportEnlookupCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy');

        Schema::connection('legacy')->create('enlookup_exam_schedules', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('exam_title');
            $table->date('exam_date');
            $table->string('status');
            $table->string('created_by');
        });

        Schema::connection('legacy')->create('enlookup_examinees', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('schedule_id');
            $table->string('examinee_no');
            $table->string('lname');
            $table->string('fname');
            $table->string('mname')->nullable();
            $table->date('date_birth');
        });

        Schema::connection('legacy')->create('enlookup_csv_import_logs', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->integer('schedule_id');
            $table->string('original_filename');
            $table->integer('total_rows');
            $table->integer('imported_rows');
            $table->integer('skipped_rows');
            $table->string('imported_by');
        });
    }

    private function legacy(): Connection
    {
        return DB::connection('legacy');
    }

    public function test_it_imports_a_schedule_its_examinees_and_its_import_log(): void
    {
        $user = User::factory()->create(['username' => 'encoder1']);

        $this->legacy()->table('enlookup_exam_schedules')->insert([
            'id' => 13, 'exam_title' => 'CSE-PPT Professional', 'exam_date' => '2026-03-08',
            'status' => 'active', 'created_by' => 'encoder1',
        ]);
        $this->legacy()->table('enlookup_examinees')->insert([
            'id' => 1001, 'schedule_id' => 13, 'examinee_no' => 'E-0001',
            'lname' => 'Dela Cruz', 'fname' => 'Juan', 'mname' => null, 'date_birth' => '1995-05-20',
        ]);
        $this->legacy()->table('enlookup_csv_import_logs')->insert([
            'id' => 5, 'schedule_id' => 13, 'original_filename' => 'list.csv',
            'total_rows' => 1, 'imported_rows' => 1, 'skipped_rows' => 0, 'imported_by' => 'encoder1',
        ]);

        $this->artisan('eris:import-enlookup')->assertSuccessful();

        $schedule = EnlookupSchedule::where('legacy_id', 13)->sole();
        $this->assertSame('CSE-PPT Professional', $schedule->exam_title);
        $this->assertSame($user->id, $schedule->created_by);

        $examinee = EnlookupExaminee::where('schedule_id', $schedule->id)->sole();
        $this->assertSame('Dela Cruz', $examinee->lname);

        $log = EnlookupImportLog::where('legacy_id', 5)->sole();
        $this->assertSame($schedule->id, $log->schedule_id);
    }

    public function test_an_unmatched_username_leaves_created_by_null(): void
    {
        $this->legacy()->table('enlookup_exam_schedules')->insert([
            'id' => 8, 'exam_title' => 'CSE-PPT Subprofessional', 'exam_date' => '2025-08-10',
            'status' => 'active', 'created_by' => 'encoder2',
        ]);

        $this->artisan('eris:import-enlookup')->assertSuccessful();

        $this->assertNull(EnlookupSchedule::where('legacy_id', 8)->sole()->created_by);
    }

    public function test_it_is_safe_to_run_twice_without_duplicating_anything(): void
    {
        $this->legacy()->table('enlookup_exam_schedules')->insert([
            'id' => 9, 'exam_title' => 'CSE-PPT Professional', 'exam_date' => '2025-08-10',
            'status' => 'active', 'created_by' => 'encoder2',
        ]);
        $this->legacy()->table('enlookup_examinees')->insert([
            'id' => 2002, 'schedule_id' => 9, 'examinee_no' => 'E-0002',
            'lname' => 'Reyes', 'fname' => 'Maria', 'mname' => null, 'date_birth' => '1998-02-14',
        ]);

        $this->artisan('eris:import-enlookup')->assertSuccessful();
        $this->artisan('eris:import-enlookup')->assertSuccessful();

        $this->assertSame(1, EnlookupSchedule::count());
        $this->assertSame(1, EnlookupExaminee::count());
    }

    public function test_it_does_not_collide_with_a_schedule_created_locally(): void
    {
        EnlookupSchedule::create([
            'exam_title' => 'Locally made', 'exam_date' => '2026-01-01', 'status' => 'active',
        ]);

        $this->legacy()->table('enlookup_exam_schedules')->insert([
            'id' => 2, 'exam_title' => 'CSE-PPT Professional', 'exam_date' => '2026-03-07',
            'status' => 'active', 'created_by' => 'encoder1',
        ]);

        $this->artisan('eris:import-enlookup')->assertSuccessful();

        $this->assertSame(2, EnlookupSchedule::count());
        $this->assertSame('Locally made', EnlookupSchedule::whereNull('legacy_id')->sole()->exam_title);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->legacy()->table('enlookup_exam_schedules')->insert([
            'id' => 20, 'exam_title' => 'Fire Officer Examination', 'exam_date' => '2026-06-07',
            'status' => 'active', 'created_by' => 'encoder1',
        ]);

        $this->artisan('eris:import-enlookup', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, EnlookupSchedule::count());
    }
}
