<?php

namespace Tests\Feature;

use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\HgeSetting;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\LegacyImporter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Concerns\BuildsLegacyHgeDatabase;
use Tests\TestCase;

class HgeLegacyImportTest extends TestCase
{
    use BuildsLegacyHgeDatabase;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->openLegacyDatabase();
    }

    public function test_it_copies_every_table_keeping_the_legacy_ids(): void
    {
        $report = $this->import();

        $this->assertSame(2, HgeGraduate::count());
        $this->assertSame(1, HgeUpload::count());
        $this->assertSame(1, HgeApplication::count());
        $this->assertSame(7, HgeGraduate::find(7)->id);
        $this->assertSame(['read' => 2, 'added' => 2], $report['counts']['latin_honor_graduates → hge_graduates']);
    }

    public function test_an_upload_gets_its_path_on_the_hge_disk(): void
    {
        $this->import();

        $this->assertSame('pdfs/SCHOOL_2025_1.pdf', HgeUpload::find(3)->path);
        $this->assertSame('templates/list.xlsx', LegacyImporter::storagePath('list.xlsx'));
    }

    public function test_user_columns_follow_the_same_username_and_stay_empty_for_nobody(): void
    {
        $user = User::factory()->create(['username' => 'lfoi']);

        $report = $this->import();

        $this->assertSame($user->id, HgeUpload::find(3)->uploaded_by);
        $this->assertSame($user->id, HgeApplication::first()->applied_by);
        $this->assertSame([1 => 'admin'], $report['unmapped_users']);
        $this->assertNull(HgeApplication::first()->approved_by);
    }

    public function test_running_it_again_adds_nothing_and_links_users_who_have_signed_in_since(): void
    {
        $this->import();
        $this->assertNull(HgeUpload::find(3)->uploaded_by);

        $user = User::factory()->create(['username' => 'LFOI']);
        $report = $this->import();

        $this->assertSame(2, HgeGraduate::count());
        $this->assertSame(0, $report['counts']['latin_honor_graduates → hge_graduates']['added']);
        $this->assertSame(0, $report['counts']['activity_log → audit_logs']['added']);
        $this->assertSame($user->id, HgeUpload::find(3)->uploaded_by);
    }

    public function test_the_activity_log_becomes_audit_log_rows_with_their_original_time(): void
    {
        $this->import();

        $row = DB::table('audit_logs')->where('action', 'hge.pdf_upload')->first();

        $this->assertSame('2026-09-01 08:00:00', $row->created_at);
        $this->assertSame('hge_legacy_activity', $row->subject_type);
        $this->assertSame(['details' => 'Uploaded list'], json_decode($row->after, true));
        $this->assertSame(2, DB::table('audit_logs')->count());
    }

    public function test_api_keys_are_not_copied(): void
    {
        $report = $this->import();

        $this->assertSame(['ai_api_key_5', 'gemini_api_key'], $report['skipped_settings']);
        $this->assertSame(['ai_key_expiry_1'], HgeSetting::pluck('key')->all());
    }

    public function test_a_dry_run_saves_nothing(): void
    {
        $report = $this->import(dryRun: true);

        $this->assertSame(2, $report['counts']['latin_honor_graduates → hge_graduates']['read']);
        $this->assertSame(0, HgeGraduate::count());
        $this->assertSame(0, DB::table('audit_logs')->count());
    }

    /**
     * @return array{counts: array<string, array{read: int, added: int}>, unmapped_users: array<int, string>, skipped_settings: list<string>}
     */
    private function import(bool $dryRun = false): array
    {
        return (new LegacyImporter($this->legacy))->run($dryRun);
    }

}
