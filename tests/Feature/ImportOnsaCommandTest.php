<?php

namespace Tests\Feature;

use App\Enums\OnsaExam;
use App\Models\OnsaExaminee;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportOnsaCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy');

        foreach (OnsaExam::cases() as $exam) {
            Schema::connection('legacy')->create("db_onsa_{$exam->value}", function (Blueprint $table) {
                $table->integer('id')->primary();
                $table->integer('examinee_no');
                $table->string('lname');
                $table->string('fname');
                $table->string('ext_name');
                $table->string('mname');
                $table->string('minitial');
                $table->string('school');
                $table->string('roomno');
                $table->string('birth_date');
                $table->string('birth_place');
                $table->string('pwd_status');
            });
        }
    }

    private function legacy(): Connection
    {
        return DB::connection('legacy');
    }

    public function test_it_copies_examinees_from_each_legacy_table_tagged_by_exam(): void
    {
        $this->legacy()->table('db_onsa_foe')->insert([
            'id' => 1, 'examinee_no' => 1, 'lname' => 'SAMPLE', 'fname' => 'MARIA ANN', 'ext_name' => '',
            'mname' => 'TEST', 'minitial' => 'T', 'school' => 'Sample National High School',
            'roomno' => '001', 'birth_date' => '19970101', 'birth_place' => 'SAMPLE TOWN', 'pwd_status' => 'F',
        ]);
        $this->legacy()->table('db_onsa_prof')->insert([
            'id' => 1, 'examinee_no' => 5, 'lname' => 'SANTOS', 'fname' => 'JUAN', 'ext_name' => 'JR',
            'mname' => '', 'minitial' => '', 'school' => 'Palo NHS',
            'roomno' => '010', 'birth_date' => '19990101', 'birth_place' => 'PALO LEYTE', 'pwd_status' => 'M',
        ]);

        $this->artisan('eris:import-onsa')->assertSuccessful();

        $foe = OnsaExaminee::where('exam', OnsaExam::Foe)->where('examinee_no', '1')->sole();
        $this->assertSame('SAMPLE', $foe->lname);
        $this->assertNull($foe->ext_name);
        $this->assertSame('TEST', $foe->mname);

        $prof = OnsaExaminee::where('exam', OnsaExam::Professional)->where('examinee_no', '5')->sole();
        $this->assertSame('JR', $prof->ext_name);
        $this->assertNull($prof->mname);
    }

    public function test_a_repeated_examinee_number_updates_the_person_instead_of_duplicating(): void
    {
        $this->legacy()->table('db_onsa_foe')->insert([
            'id' => 1, 'examinee_no' => 1, 'lname' => 'OLD NAME', 'fname' => 'X', 'ext_name' => '',
            'mname' => '', 'minitial' => '', 'school' => 'A', 'roomno' => '001',
            'birth_date' => '19970101', 'birth_place' => 'Y', 'pwd_status' => 'F',
        ]);

        $this->artisan('eris:import-onsa')->assertSuccessful();

        $this->legacy()->table('db_onsa_foe')->where('id', 1)->update(['lname' => 'NEW NAME']);

        $this->artisan('eris:import-onsa')->assertSuccessful();

        $this->assertSame(1, OnsaExaminee::count());
        $this->assertSame('NEW NAME', OnsaExaminee::sole()->lname);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->legacy()->table('db_onsa_poe')->insert([
            'id' => 1, 'examinee_no' => 9, 'lname' => 'A', 'fname' => 'B', 'ext_name' => '',
            'mname' => '', 'minitial' => '', 'school' => 'C', 'roomno' => '001',
            'birth_date' => '20000101', 'birth_place' => 'D', 'pwd_status' => 'M',
        ]);

        $this->artisan('eris:import-onsa', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, OnsaExaminee::count());
    }
}
