<?php

namespace Tests\Feature;

use App\Models\CopiRecord;
use Illuminate\Database\Connection;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ImportCopiCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config(['database.connections.legacy' => ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => '']]);
        DB::purge('legacy');

        Schema::connection('legacy')->create('copi_db', function (Blueprint $table) {
            $table->integer('id')->primary();
            $table->string('name');
            $table->string('subject');
            $table->string('docket_no');
            $table->string('reso_no');
            $table->string('date_reso');
            $table->string('decision');
            $table->string('error');
            $table->string('correction');
            $table->string('remarks');
            $table->string('file_path')->nullable();
        });
    }

    private function legacy(): Connection
    {
        return DB::connection('legacy');
    }

    public function test_it_copies_records_keeping_their_ids_and_splits_the_subject(): void
    {
        $this->legacy()->table('copi_db')->insert([
            'id' => 4,
            'name' => 'SAMPLE, MARIA ANN O.',
            'subject' => 'PLACE OF BIRTH, DATE OF BIRTH',
            'docket_no' => 'ESD-N0000000001',
            'reso_no' => '21-00001',
            'date_reso' => '2021-06-23',
            'decision' => 'GRANTED',
            'error' => 'TOWN A, SAMPLE PROVINCE',
            'correction' => 'TOWN B, SAMPLE PROVINCE',
            'remarks' => '',
            'file_path' => 'uploads/copi/2021-06-23/21-00001/SAMPLE.pdf',
        ]);

        $this->artisan('eris:import-copi')->assertSuccessful();

        $record = CopiRecord::find(4);
        $this->assertNotNull($record);
        $this->assertSame('SAMPLE, MARIA ANN O.', $record->name);
        $this->assertSame(['Place of Birth', 'Date of Birth'], $record->subjects);
        $this->assertSame('2021-06-23', $record->date_reso->toDateString());
        $this->assertSame('copi/2021-06-23/21-00001/SAMPLE.pdf', $record->file_path);
    }

    public function test_it_treats_an_empty_remarks_string_as_null(): void
    {
        $this->legacy()->table('copi_db')->insert([
            'id' => 7,
            'name' => 'A, B',
            'subject' => 'GENDER',
            'docket_no' => 'D',
            'reso_no' => 'R',
            'date_reso' => '2020-01-01',
            'decision' => 'GRANTED',
            'error' => 'MALE',
            'correction' => 'FEMALE',
            'remarks' => '',
            'file_path' => null,
        ]);

        $this->artisan('eris:import-copi')->assertSuccessful();

        $this->assertNull(CopiRecord::find(7)->remarks);
    }

    public function test_dry_run_saves_nothing(): void
    {
        $this->legacy()->table('copi_db')->insert([
            'id' => 11,
            'name' => 'A, B',
            'subject' => 'SUFFIX',
            'docket_no' => 'D',
            'reso_no' => 'R',
            'date_reso' => '2020-01-01',
            'decision' => 'GRANTED',
            'error' => 'X',
            'correction' => 'Y',
            'remarks' => '',
            'file_path' => null,
        ]);

        $this->artisan('eris:import-copi', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame(0, CopiRecord::count());
    }

    public function test_it_is_safe_to_run_twice(): void
    {
        $this->legacy()->table('copi_db')->insert([
            'id' => 9,
            'name' => 'A, B',
            'subject' => 'NAME',
            'docket_no' => 'D',
            'reso_no' => 'R',
            'date_reso' => '2020-01-01',
            'decision' => 'GRANTED',
            'error' => 'X',
            'correction' => 'Y',
            'remarks' => 'note',
            'file_path' => null,
        ]);

        $this->artisan('eris:import-copi')->assertSuccessful();
        $this->artisan('eris:import-copi')->assertSuccessful();

        $this->assertSame(1, CopiRecord::count());
    }
}
