<?php

namespace Tests\Feature;

use App\Enums\Eligibility;
use App\Models\SpelsEligible;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportSpelsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy');

        foreach (Eligibility::cases() as $eligibility) {
            Schema::connection('legacy')->create("db_{$eligibility->value}", function (Blueprint $table) {
                $table->integer('id')->primary();
                $table->string('certno');
                $table->string('issuedate');
                $table->string('effdate');
                $table->string('lname');
                $table->string('fname');
                $table->string('mname');
                $table->string('extname');
                $table->string('bdate');
                $table->string('pbirth');
            });
        }
    }

    private function legacy(): Connection
    {
        return DB::connection('legacy');
    }

    public function test_it_copies_eligibles_from_each_legacy_table_tagged_by_eligibility(): void
    {
        $this->legacy()->table('db_hge')->insert([
            'id' => 1, 'certno' => '100000000001', 'issuedate' => '03-Jan-11', 'effdate' => '08-Apr-10',
            'lname' => 'SAMPLE', 'fname' => 'MARIA ANN', 'mname' => 'TEST', 'extname' => '',
            'bdate' => '01-Jan-90', 'pbirth' => 'SAMPLE TOWN',
        ]);

        $this->artisan('eris:import-spels')->assertSuccessful();

        $eligible = SpelsEligible::where('eligibility', Eligibility::HonorGraduate)->where('certno', '100000000001')->sole();
        $this->assertSame('SAMPLE', $eligible->lname);
        $this->assertSame('2011-01-03', $eligible->issue_date->toDateString());
        $this->assertSame('2010-04-08', $eligible->eff_date->toDateString());
        $this->assertSame('1990-01-01', $eligible->birth_date->toDateString());
        $this->assertNull($eligible->extname);
    }

    public function test_a_repeated_certno_for_the_same_person_updates_them(): void
    {
        $this->legacy()->table('db_boe')->insert([
            'id' => 1, 'certno' => '1', 'issuedate' => '03-Jan-11', 'effdate' => '08-Apr-10',
            'lname' => 'CRUZ', 'fname' => 'JUAN', 'mname' => '', 'extname' => '', 'bdate' => '01-Jan-90', 'pbirth' => 'X',
        ]);
        $this->legacy()->table('db_boe')->insert([
            'id' => 2, 'certno' => '1', 'issuedate' => '04-Jan-11', 'effdate' => '08-Apr-10',
            'lname' => 'CRUZ', 'fname' => 'JUAN', 'mname' => '', 'extname' => '', 'bdate' => '01-Jan-90', 'pbirth' => 'X',
        ]);

        $this->artisan('eris:import-spels')->assertSuccessful();

        $this->assertSame(1, SpelsEligible::count());
        $this->assertSame('2011-01-04', SpelsEligible::sole()->issue_date->toDateString());
    }

    public function test_a_certno_reused_for_a_different_person_is_skipped_and_reported(): void
    {
        $this->legacy()->table('db_bhw')->insert([
            'id' => 1, 'certno' => '1', 'issuedate' => '03-Jan-11', 'effdate' => '08-Apr-10',
            'lname' => 'CRUZ', 'fname' => 'JUAN', 'mname' => '', 'extname' => '', 'bdate' => '01-Jan-90', 'pbirth' => 'X',
        ]);
        $this->legacy()->table('db_bhw')->insert([
            'id' => 2, 'certno' => '1', 'issuedate' => '04-Jan-11', 'effdate' => '08-Apr-10',
            'lname' => 'REYES', 'fname' => 'ANA', 'mname' => '', 'extname' => '', 'bdate' => '01-Jan-90', 'pbirth' => 'X',
        ]);

        $this->artisan('eris:import-spels')->assertSuccessful();

        $eligible = SpelsEligible::sole();
        $this->assertSame('CRUZ', $eligible->lname);
    }

    public function test_it_is_safe_to_run_twice_without_duplicating_anything(): void
    {
        $this->legacy()->table('db_cat1')->insert([
            'id' => 1, 'certno' => '1', 'issuedate' => '03-Jan-11', 'effdate' => '08-Apr-10',
            'lname' => 'CRUZ', 'fname' => 'JUAN', 'mname' => '', 'extname' => '', 'bdate' => '01-Jan-90', 'pbirth' => 'X',
        ]);

        $this->artisan('eris:import-spels')->assertSuccessful();
        $this->artisan('eris:import-spels')->assertSuccessful();

        $this->assertSame(1, SpelsEligible::count());
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->legacy()->table('db_edp')->insert([
            'id' => 1, 'certno' => '1', 'issuedate' => '03-Jan-11', 'effdate' => '08-Apr-10',
            'lname' => 'CRUZ', 'fname' => 'JUAN', 'mname' => '', 'extname' => '', 'bdate' => '01-Jan-90', 'pbirth' => 'X',
        ]);

        $this->artisan('eris:import-spels', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, SpelsEligible::count());
    }
}
