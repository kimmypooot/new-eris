<?php

namespace Tests\Feature;

use App\Enums\UploadStatus;
use App\Jobs\ExtractUploadChunk;
use App\Models\HgeApplication;
use App\Models\HgeDraft;
use App\Models\HgeGraduate;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\Extraction\ChunkRunner;
use App\Support\Hge\Extraction\PdfTools;
use App\Support\Hge\Reextraction;
use App\Support\Hge\TemplateSheet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use OpenSpout\Common\Entity\Row;
use OpenSpout\Writer\XLSX\Writer;
use Tests\TestCase;

class HgeReextractionTest extends TestCase
{
    use RefreshDatabase;

    private HgeUpload $upload;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('hge');
        config(['hge.ai.chunk_page_size' => 2, 'hge.ai.slots' => [['provider' => 'gemini', 'key' => 'k1', 'expires' => null]]]);
        $this->upload = HgeUpload::factory()->create(['school_year' => '2025', 'extraction_status' => UploadStatus::Reviewed, 'records_extracted' => 3, 'stored_filename' => 'LIST_2025_1.pdf', 'path' => 'pdfs/LIST_2025_1.pdf']);
        Storage::disk('hge')->put('pdfs/LIST_2025_1.pdf', '%PDF-1.4');
    }

    private function saved(string $name, bool $applied = false): HgeGraduate
    {
        $graduate = HgeGraduate::factory()->create(['upload_id' => $this->upload->id, 'school_id' => $this->upload->school_id, 'graduate_name' => $name, 'course' => 'OLD COURSE']);
        $applied && HgeApplication::factory()->create(['graduate_id' => $graduate->id, 'application_date' => '2026-01-15']);

        return $graduate;
    }

    /**
     * @return array<string, mixed>
     */
    private function newRow(string $name): array
    {
        return ['graduate_name' => $name, 'course' => 'NEW COURSE', 'latin_honor' => 'CUM LAUDE', 'graduation_date' => '2025-05-30', 'graduation_year' => 2025, 'source' => 'ai'];
    }

    public function test_a_row_with_the_name_of_an_applied_record_is_dropped_and_the_applied_record_comes_first_locked(): void
    {
        $applied = $this->saved('APPLIED, ONE', applied: true);
        $plain = $this->saved('PLAIN, ONE');

        $merged = Reextraction::merge($this->upload, [$this->newRow('Applied One'), $this->newRow('plain, one'), $this->newRow('FRESH, ONE')]);

        $this->assertSame(['kept' => 1, 'skipped' => 1], ['kept' => $merged['kept'], 'skipped' => $merged['skipped']]);
        $this->assertSame(['APPLIED, ONE', 'plain, one', 'FRESH, ONE'], array_column($merged['rows'], 'graduate_name'));
        $this->assertTrue($merged['rows'][0]['locked']);
        $this->assertSame($applied->id, $merged['rows'][0]['id']);
        $this->assertSame('2026-01-15', $merged['rows'][0]['applied_on']);
        $this->assertSame('OLD COURSE', $merged['rows'][0]['course']);
        $this->assertSame($plain->id, $merged['rows'][1]['id']);
        $this->assertArrayNotHasKey('id', $merged['rows'][2]);
    }

    public function test_later_chunks_do_not_add_the_locked_rows_again_and_do_not_reuse_a_taken_id(): void
    {
        $applied = $this->saved('APPLIED, ONE', applied: true);
        $plain = $this->saved('PLAIN, ONE');
        $staged = [['id' => $plain->id, 'graduate_name' => 'PLAIN, ONE']];

        $merged = Reextraction::merge($this->upload, [$this->newRow('PLAIN, ONE'), $this->newRow('APPLIED, ONE')], $staged, addLocked: false);

        $this->assertSame(['PLAIN, ONE'], array_column($merged['rows'], 'graduate_name'));
        $this->assertArrayNotHasKey('id', $merged['rows'][0]);
        $this->assertSame(1, $merged['skipped']);
    }

    public function test_an_upload_with_nothing_saved_gets_its_rows_unchanged(): void
    {
        $fresh = HgeUpload::factory()->create();
        $rows = [$this->newRow('A, A')];

        $this->assertSame(['rows' => $rows, 'kept' => 0, 'skipped' => 0], Reextraction::merge($fresh, $rows));
    }

    public function test_an_ai_re_extraction_stages_the_merged_rows_and_leaves_the_saved_records_alone(): void
    {
        $applied = $this->saved('APPLIED, ONE', applied: true);
        $plain = $this->saved('PLAIN, ONE');
        $gone = $this->saved('GONE, ONE');
        Http::fake(['*' => Http::response(['candidates' => [['content' => ['parts' => [['text' => json_encode([$this->newRow('APPLIED, ONE'), $this->newRow('PLAIN, ONE'), $this->newRow('NEW, ONE')])]]]]]])]);
        $pdf = new class extends PdfTools
        {
            public function countPages(string $path): ?int
            {
                return 2;
            }

            public function slice(string $path, int $first, int $last): ?string
            {
                return tempnam(sys_get_temp_dir(), 'hge');
            }
        };

        $outcome = (new ChunkRunner($pdf))->run($this->upload, false, microtime(true), null, fn () => null);

        $this->assertTrue($outcome->ok);
        $rows = HgeDraft::firstOrFail()->rows;
        $this->assertSame(['APPLIED, ONE', 'PLAIN, ONE', 'NEW, ONE'], array_column($rows, 'graduate_name'));
        $this->assertTrue($rows[0]['locked']);
        $this->assertSame($plain->id, $rows[1]['id']);
        // Nothing saved changed: the third record is still there until the review is saved.
        $this->assertSame(3, HgeGraduate::where('upload_id', $this->upload->id)->count());
        $this->assertSame('OLD COURSE', $plain->fresh()->course);
        $this->assertTrue($gone->exists);
        $this->assertSame(3, $this->upload->refresh()->records_extracted);
        $this->assertSame(UploadStatus::Draft, $this->upload->extraction_status);
    }

    public function test_saving_the_re_extracted_review_replaces_the_unapplied_records_and_bins_those_left_out(): void
    {
        $applied = $this->saved('APPLIED, ONE', applied: true);
        $plain = $this->saved('PLAIN, ONE');
        $gone = $this->saved('GONE, ONE');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson("/hge/review/{$this->upload->id}/save", ['rows' => [
            [...$this->newRow('APPLIED, ONE'), 'id' => $applied->id, 'locked' => true, 'applied_on' => '2026-01-15'],
            [...$this->newRow('PLAIN, ONE'), 'id' => $plain->id],
            $this->newRow('NEW, ONE'),
        ]])->assertOk()->assertJsonPath('removed_count', 1);

        $this->assertSame('OLD COURSE', $applied->fresh()->course);
        $this->assertSame('NEW COURSE', $plain->fresh()->course);
        $this->assertDatabaseMissing('hge_graduates', ['id' => $gone->id]);
        $this->assertDatabaseHas('hge_recycled_graduates', ['original_id' => $gone->id, 'deleted_via' => 'review_edit']);
        $this->assertSame(3, $this->upload->refresh()->records_extracted);
    }

    public function test_the_extract_endpoint_refuses_a_saved_upload_unless_a_re_extraction_is_asked_for(): void
    {
        Queue::fake();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->postJson("/hge/uploads/{$this->upload->id}/extract")->assertStatus(422);
        Queue::assertNothingPushed();

        $this->actingAs($admin)->postJson("/hge/uploads/{$this->upload->id}/extract", ['reextract' => 1])->assertOk();
        Queue::assertPushed(ExtractUploadChunk::class);
    }

    public function test_a_template_can_be_read_again_and_merged_with_the_saved_records(): void
    {
        $template = HgeUpload::factory()->create(['extraction_status' => UploadStatus::Reviewed, 'stored_filename' => 'T_2025_1.xlsx', 'path' => 'templates/T_2025_1.xlsx']);
        $applied = HgeGraduate::factory()->create(['upload_id' => $template->id, 'school_id' => $template->school_id, 'graduate_name' => 'DELA CRUZ, JUAN']);
        HgeApplication::factory()->create(['graduate_id' => $applied->id]);

        $path = Storage::disk('hge')->path($template->path);
        @mkdir(dirname($path), 0777, true);
        $writer = new Writer;
        $writer->openToFile($path);
        foreach ([['SAMPLE'], [' '], ['24/07/2025'], ['2025'], [' '], TemplateSheet::COLUMN_HEADERS, [1, 'Dela Cruz', 'Juan', '', 'cum laude', 'BSIT'], [2, 'Reyes', 'Ana', '', 'cum laude', 'BSN']] as $row) {
            $writer->addRow(Row::fromValues($row));
        }
        $writer->close();

        $this->actingAs(User::factory()->admin()->create())->postJson("/hge/uploads/{$template->id}/reread")->assertOk()->assertJsonPath('rows', 2);

        $rows = HgeDraft::firstOrFail()->rows;
        $this->assertSame(['DELA CRUZ, JUAN', 'REYES, ANA'], array_column($rows, 'graduate_name'));
        $this->assertTrue($rows[0]['locked']);
        $this->assertSame(UploadStatus::Extracted, $template->refresh()->extraction_status);
    }

    public function test_only_a_template_upload_can_be_read_again_as_a_template(): void
    {
        $this->actingAs(User::factory()->admin()->create())->postJson("/hge/uploads/{$this->upload->id}/reread")->assertStatus(422);
    }
}
