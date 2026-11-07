<?php

namespace Tests\Feature;

use App\Jobs\SplitAtonUpload;
use App\Models\AtonSignatory;
use App\Models\AtonSplit;
use App\Models\AtonUpload;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Aton\PageInfo;
use App\Support\Aton\SignatureStamper;
use FPDF;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AtonTest extends TestCase
{
    use RefreshDatabase;

    /**
     * A certificate PDF with one page per entry: a name and examinee number,
     * or null for a page that says nothing readable.
     *
     * @param  list<array{string, string}|null>  $pages
     */
    private function certificates(array $pages): string
    {
        $pdf = new FPDF;

        foreach ($pages as $page) {
            $pdf->AddPage();
            $pdf->SetFont('Arial', '', 12);

            if ($page === null) {
                $pdf->Cell(0, 10, 'Nothing useful here', 0, 1);

                continue;
            }

            $pdf->Cell(0, 10, 'CSC RO VIII Certificate of Eligibility 20260125', 0, 1);
            $pdf->Cell(0, 10, "This certifies that {$page[0]} took and passed", 0, 1);
            $pdf->Cell(0, 10, "Examinee No.: 2026-01-{$page[1]}", 0, 1);
        }

        return $pdf->Output('S');
    }

    /**
     * @param  list<array{string, string}|null>  $pages
     */
    private function upload(User $user, array $pages, string $name = 'batch.pdf'): AtonUpload
    {
        Storage::fake('local');

        $this->actingAs($user)
            ->post('/aton/files', ['files' => [UploadedFile::fake()->createWithContent($name, $this->certificates($pages))]])
            ->assertRedirect();

        return AtonUpload::latest('id')->firstOrFail();
    }

    public function test_only_an_admin_can_open_aton(): void
    {
        $user = User::factory()->create();

        foreach (['/aton', '/aton/files', '/aton/activity'] as $path) {
            $this->actingAs($user)->get($path)->assertForbidden();
            $this->actingAs(User::factory()->admin()->create())->get($path)->assertOk();
        }
    }

    public function test_a_page_gives_its_cseppt_name_and_examinee_number(): void
    {
        $text = "CSC RO VIII Certificate 20260125\nThis certifies that Ana María Piña-Ñor, Jr. took and passed\nExaminee No.: 2026-01-123456";

        $this->assertSame(['cseppt' => '20260125', 'name' => 'ANA_MARÍA_PIÑAÑOR_JR', 'exam_no' => '123456'], PageInfo::parse($text));
        $this->assertSame('JUAN_Ñ', PageInfo::sanitize('juan  ñ'));
        $this->assertSame('ANNE_F_BIANES', PageInfo::parse("CSC RO VIII 20260125
This certifies that ANNE F.
BIANES took and 
passed the exam
Examinee No.: 2026-01-000207")['name']);
        $this->assertSame(['cseppt' => 'UNKNOWN', 'name' => 'NO_NAME', 'exam_no' => 'NO_EXAM'], PageInfo::parse('nothing'));
        $this->assertTrue(PageInfo::incomplete(PageInfo::parse('nothing')));
        $this->assertFalse(PageInfo::incomplete(PageInfo::parse($text)));
    }

    public function test_an_upload_is_split_into_one_named_file_per_page(): void
    {
        $admin = User::factory()->admin()->create();

        $upload = $this->upload($admin, [['Juan A. Dela Cruz', '111111'], ['Maria B. Santos', '222222'], null]);

        $this->assertSame(AtonUpload::DONE, $upload->status);
        $this->assertSame(3, $upload->total_pages);
        $this->assertSame(3, $upload->pages_done);
        $this->assertSame(3, $upload->written);
        $this->assertSame(1, $upload->flagged);
        $this->assertEqualsCanonicalizing(
            ['20260125_JUAN_A_DELA_CRUZ_111111.pdf', '20260125_MARIA_B_SANTOS_222222.pdf', 'UNKNOWN_NO_NAME_NO_EXAM.pdf'],
            AtonSplit::pluck('filename')->all(),
        );
        AtonSplit::all()->each(fn (AtonSplit $split) => $this->assertStringStartsWith('%PDF', Storage::get($split->path)));
        $this->assertTrue(AtonSplit::where('filename', 'UNKNOWN_NO_NAME_NO_EXAM.pdf')->value('needs_review'));
        Storage::disk('local')->assertExists($upload->path);
        $this->assertTrue(AuditLog::where('action', 'aton.uploaded')->exists());
    }

    public function test_a_repeated_name_is_kept_with_a_number_and_flagged(): void
    {
        $this->upload(User::factory()->admin()->create(), [['Juan A. Dela Cruz', '111111'], ['Juan A. Dela Cruz', '111111']]);

        $this->assertEqualsCanonicalizing(['20260125_JUAN_A_DELA_CRUZ_111111.pdf', '20260125_JUAN_A_DELA_CRUZ_111111_2.pdf'], AtonSplit::pluck('filename')->all());
        $this->assertSame(AtonSplit::DUPLICATE_KEY, AtonSplit::where('filename', 'like', '%_2.pdf')->value('review_reason'));
    }

    public function test_the_job_is_queued_when_a_file_is_uploaded(): void
    {
        Queue::fake();
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())
            ->post('/aton/files', ['files' => [UploadedFile::fake()->createWithContent('a.pdf', $this->certificates([['Ana', '111111']]))]]);

        Queue::assertPushed(SplitAtonUpload::class);
        $this->assertSame(AtonUpload::QUEUED, AtonUpload::firstOrFail()->status);
    }

    public function test_a_file_that_is_not_a_pdf_is_refused(): void
    {
        Storage::fake('local');

        $this->actingAs(User::factory()->admin()->create())
            ->post('/aton/files', ['files' => [UploadedFile::fake()->createWithContent('fake.pdf', 'plain text, not a pdf')]])
            ->assertSessionHasErrors('files');

        $this->assertSame(0, AtonUpload::count());
    }

    public function test_splitting_again_keeps_signatories_and_print_marks(): void
    {
        $admin = User::factory()->admin()->create();
        $upload = $this->upload($admin, [['Juan A. Dela Cruz', '111111'], ['Maria B. Santos', '222222']]);
        $signed = AtonSplit::where('exam_no', '111111')->firstOrFail();
        $signed->update(['signatory_name' => 'ANNA LEE', 'signatory_title' => 'Director', 'printed_at' => now()]);
        $oldPath = $signed->path;

        $this->actingAs($admin)->post("/aton/files/{$upload->id}/resplit")->assertRedirect();

        $again = AtonSplit::where('exam_no', '111111')->firstOrFail();
        $this->assertNotSame($signed->id, $again->id);
        $this->assertSame('ANNA LEE', $again->signatory_name);
        $this->assertNotNull($again->printed_at);
        $this->assertNull(AtonSplit::where('exam_no', '222222')->value('signatory_name'));
        $this->assertSame(2, AtonSplit::count());
        Storage::disk('local')->assertExists($oldPath);
        $this->assertSame(AtonUpload::DONE, $upload->refresh()->status);
    }

    public function test_an_upload_still_being_split_cannot_be_split_again_or_deleted(): void
    {
        $admin = User::factory()->admin()->create();
        $upload = AtonUpload::factory()->create(['status' => AtonUpload::PROCESSING]);

        $this->actingAs($admin)->post("/aton/files/{$upload->id}/resplit")->assertSessionHasErrors('upload');
        $this->actingAs($admin)->delete("/aton/files/{$upload->id}")->assertSessionHasErrors('upload');

        $this->assertSame(1, AtonUpload::count());
    }

    public function test_deleting_an_upload_removes_its_files_and_splits(): void
    {
        $admin = User::factory()->admin()->create();
        $upload = $this->upload($admin, [['Juan A. Dela Cruz', '111111']]);
        $paths = [$upload->path, AtonSplit::firstOrFail()->path];

        $this->actingAs($admin)->delete("/aton/files/{$upload->id}")->assertRedirect();

        $this->assertSame(0, AtonUpload::count());
        $this->assertSame(0, AtonSplit::count());
        foreach ($paths as $path) {
            Storage::disk('local')->assertMissing($path);
        }
        $this->assertTrue(AuditLog::where('action', 'aton.upload_deleted')->exists());
    }

    public function test_the_splits_of_an_upload_download_as_a_zip_and_the_original_can_be_viewed(): void
    {
        $admin = User::factory()->admin()->create();
        $upload = $this->upload($admin, [['Juan A. Dela Cruz', '111111'], ['Maria B. Santos', '222222']]);

        $zip = $this->actingAs($admin)->get("/aton/files/{$upload->id}/download")->assertOk();
        $archive = new \ZipArchive;
        $archive->open($zip->baseResponse->getFile()->getPathname());
        $this->assertSame(2, $archive->numFiles);
        $this->assertNotFalse($archive->locateName('20260125_JUAN_A_DELA_CRUZ_111111.pdf'));

        $this->actingAs($admin)->get("/aton/files/{$upload->id}/original")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($admin)->get('/aton/files/'.AtonUpload::factory()->create()->id.'/download')->assertSessionHasErrors('upload');
    }

    public function test_a_certificate_is_viewed_signed_and_unsigned_without_changing_the_stored_file(): void
    {
        $admin = User::factory()->admin()->create();
        $this->upload($admin, [['Juan A. Dela Cruz', '111111']]);
        $split = AtonSplit::firstOrFail();
        $original = Storage::get($split->path);

        $this->actingAs($admin)->get("/aton/splits/{$split->id}/file")->assertOk()->assertHeader('content-type', 'application/pdf');
        $this->actingAs($admin)->get("/aton/splits/{$split->id}/signed")->assertNotFound();

        $this->actingAs($admin)->post("/aton/splits/{$split->id}/sign", ['signatory_name' => 'anna lee', 'signatory_title' => 'Director IV'])->assertRedirect();
        $this->assertSame('ANNA LEE', $split->refresh()->signatory_name);

        $signed = $this->actingAs($admin)->get("/aton/splits/{$split->id}/signed")->assertOk();
        $this->assertStringStartsWith('%PDF', $signed->getContent());
        $this->assertNotSame($original, $signed->getContent());
        $this->assertSame($original, Storage::get($split->path));

        $this->actingAs($admin)->delete("/aton/splits/{$split->id}/sign")->assertRedirect();
        $this->assertNull($split->refresh()->signatory_name);
        $this->assertSame($original, Storage::get($split->path));
        $this->assertTrue(AuditLog::whereIn('action', ['aton.signed', 'aton.unsigned', 'aton.viewed_signed'])->count() === 3);
    }

    public function test_signing_needs_a_name_and_a_title(): void
    {
        $admin = User::factory()->admin()->create();
        $split = AtonSplit::factory()->create();

        $this->actingAs($admin)->post("/aton/splits/{$split->id}/sign", ['signatory_name' => 'Anna'])->assertSessionHasErrors('signatory_title');
    }

    public function test_marking_printed_is_recorded(): void
    {
        $admin = User::factory()->admin()->create();
        $split = AtonSplit::factory()->create();

        $this->actingAs($admin)->post("/aton/splits/{$split->id}/printed")->assertRedirect();

        $this->assertNotNull($split->refresh()->printed_at);
        $this->assertTrue(AuditLog::where('action', 'aton.printed')->exists());
    }

    public function test_a_certificate_is_renamed_moved_and_cleared_of_review(): void
    {
        $admin = User::factory()->admin()->create();
        $this->upload($admin, [null]);
        $split = AtonSplit::firstOrFail();
        $oldPath = $split->path;

        $this->actingAs($admin)->put("/aton/splits/{$split->id}/rename", ['cseppt' => '20260125', 'name' => 'Pedro Peña', 'exam_no' => '333333'])->assertRedirect();

        $split->refresh();
        $this->assertSame('20260125_PEDRO_PEÑA_333333.pdf', $split->filename);
        $this->assertFalse($split->needs_review);
        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($split->path);
    }

    public function test_renaming_onto_a_taken_name_adds_a_number_and_flags_it(): void
    {
        $admin = User::factory()->admin()->create();
        $this->upload($admin, [['Juan A. Dela Cruz', '111111'], null]);
        $other = AtonSplit::where('cseppt', 'UNKNOWN')->firstOrFail();

        $this->actingAs($admin)->put("/aton/splits/{$other->id}/rename", ['cseppt' => '20260125', 'name' => 'Juan A Dela Cruz', 'exam_no' => '111111'])->assertRedirect();

        $this->assertSame('20260125_JUAN_A_DELA_CRUZ_111111_2.pdf', $other->refresh()->filename);
        $this->assertTrue($other->needs_review);
        $this->assertSame(AtonSplit::DUPLICATE_KEY, $other->review_reason);
    }

    public function test_a_rename_to_nothing_usable_is_refused(): void
    {
        $split = AtonSplit::factory()->create();

        $this->actingAs(User::factory()->admin()->create())->put("/aton/splits/{$split->id}/rename", ['cseppt' => '2026', 'name' => '---', 'exam_no' => '1'])->assertSessionHasErrors('name');
    }

    public function test_the_home_page_searches_and_filters(): void
    {
        $admin = User::factory()->admin()->create();
        AtonSplit::factory()->create(['name' => 'JUAN_DELA_CRUZ', 'exam_no' => '111111']);
        AtonSplit::factory()->create(['name' => 'MARIA_SANTOS', 'exam_no' => '222222', 'printed_at' => now()]);
        AtonSplit::factory()->needingReview()->create(['name' => 'PEDRO_REYES']);

        $this->actingAs($admin)->get('/aton?search=juan dela')->assertInertia(fn ($page) => $page->has('splits.data', 1)->where('splits.data.0.exam_no', '111111'));
        $this->actingAs($admin)->get('/aton?search=222222')->assertInertia(fn ($page) => $page->has('splits.data', 1));
        $this->actingAs($admin)->get('/aton?status=printed')->assertInertia(fn ($page) => $page->has('splits.data', 1)->where('splits.data.0.name', 'MARIA_SANTOS'));
        $this->actingAs($admin)->get('/aton?status=needs_review')->assertInertia(fn ($page) => $page->has('splits.data', 1)->where('splits.data.0.name', 'PEDRO_REYES'));
        $this->actingAs($admin)->get('/aton?sort=bogus;drop')->assertOk()->assertInertia(fn ($page) => $page->has('splits.data', 3)->where('stats.splits', 3));
    }

    public function test_saved_signatories_can_be_added_changed_and_deleted(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/aton/signatories', ['name' => 'anna lee', 'title' => 'Director IV'])->assertRedirect();
        $signatory = AtonSignatory::firstOrFail();
        $this->assertSame('ANNA LEE', $signatory->name);

        $this->actingAs($admin)->put("/aton/signatories/{$signatory->id}", ['name' => 'Anna Lee', 'title' => 'Director III'])->assertRedirect();
        $this->assertSame('Director III', $signatory->refresh()->title);

        $this->actingAs($admin)->get('/aton')->assertInertia(fn ($page) => $page->has('signatories', 1));

        $this->actingAs($admin)->delete("/aton/signatories/{$signatory->id}")->assertRedirect();
        $this->assertSame(0, AtonSignatory::count());
    }

    public function test_the_activity_page_lists_only_aton_actions(): void
    {
        $admin = User::factory()->admin()->create();
        $split = AtonSplit::factory()->create();
        $this->actingAs($admin)->post("/aton/splits/{$split->id}/printed");
        AuditLog::record('copi.created', null, user: $admin);

        $this->actingAs($admin)->get('/aton/activity')->assertInertia(fn ($page) => $page
            ->has('log.data', 1)
            ->where('log.data.0.action', 'printed')
            ->where('log.data.0.detail', $split->filename));
    }

    public function test_the_signature_box_sits_at_the_right_margin_and_fits_the_wider_line(): void
    {
        $box = SignatureStamper::box(297.0, 80.0, 60.0);

        $this->assertSame(100.0, $box['width']);
        $this->assertSame(297.0 - 100.0 - 20.0, $box['x']);
        $this->assertSame(168, $box['y']);
        $this->assertSame(20, $box['height']);
    }
}
