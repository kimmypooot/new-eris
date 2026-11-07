<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\EnlookupExaminee;
use App\Models\EnlookupSchedule;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class EnlookupTest extends TestCase
{
    use RefreshDatabase;

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('examinees.csv', $content);
    }

    public function test_only_an_admin_can_open_enlookup(): void
    {
        $this->actingAs(User::factory()->create())->get('/enlookup')->assertForbidden();
        $this->actingAs(User::factory()->admin()->create())->get('/enlookup')->assertOk();
    }

    public function test_the_list_searches_and_counts_examinees(): void
    {
        $schedule = EnlookupSchedule::factory()->create(['exam_title' => 'CSE-PPT March']);
        EnlookupSchedule::factory()->create(['exam_title' => 'Other exam']);
        EnlookupExaminee::factory()->count(3)->create(['schedule_id' => $schedule->id]);

        $this->actingAs(User::factory()->admin()->create())
            ->get('/enlookup?search=March')
            ->assertInertia(fn ($page) => $page
                ->component('Enlookup/Index')
                ->has('schedules.data', 1)
                ->where('schedules.data.0.examinees_count', 3));
    }

    public function test_a_schedule_is_added_edited_and_deleted_with_its_examinees(): void
    {
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/enlookup', ['exam_title' => 'CSE-PPT', 'exam_date' => '2026-11-15', 'status' => 'active'])->assertSessionHasNoErrors();
        $schedule = EnlookupSchedule::sole();
        $this->assertSame($admin->id, $schedule->created_by);

        $this->put("/enlookup/{$schedule->id}", ['exam_title' => 'CSE-PPT II', 'exam_date' => '2026-11-15', 'status' => 'completed']);
        $this->assertSame('CSE-PPT II', $schedule->fresh()->exam_title);

        EnlookupExaminee::factory()->create(['schedule_id' => $schedule->id]);
        $this->delete("/enlookup/{$schedule->id}");

        $this->assertSame(0, EnlookupSchedule::count());
        $this->assertSame(0, EnlookupExaminee::count());
        $this->assertTrue(AuditLog::where('action', 'enlookup.schedule.deleted')->exists());
    }

    public function test_a_schedule_needs_a_title_a_real_date_and_a_known_status(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post('/enlookup', ['exam_title' => '', 'exam_date' => '15/11/2026', 'status' => 'bogus'])
            ->assertSessionHasErrors(['exam_title', 'exam_date', 'status']);
    }

    public function test_a_csv_is_imported_and_a_repeated_examinee_is_updated(): void
    {
        $schedule = EnlookupSchedule::factory()->create();
        $admin = User::factory()->admin()->create();
        // A BOM, a Windows-1252 ñ, and the columns out of order.
        $content = "\xEF\xBB\xBFexaminee_no,LNAME,fname,mname,date_birth\n000123,Pe\xF1a,Juan,Cruz,1990-02-03\n000124,Reyes,Ana,,1991-04-05\n";

        $this->actingAs($admin)->post("/enlookup/{$schedule->id}/import", ['csv_file' => $this->csv($content)])->assertSessionHasNoErrors();

        $this->assertSame(2, $schedule->examinees()->count());
        $this->assertSame('Peña', $schedule->examinees()->where('examinee_no', '000123')->value('lname'));
        $this->assertDatabaseHas('enlookup_import_logs', ['schedule_id' => $schedule->id, 'imported_rows' => 2, 'imported_by' => $admin->id]);

        $this->post("/enlookup/{$schedule->id}/import", ['csv_file' => $this->csv("examinee_no,lname,fname,mname,date_birth\n000123,Peña,Juan Carlos,Cruz,1990-02-03\n")]);

        $this->assertSame(2, $schedule->examinees()->count());
        $this->assertSame('Juan Carlos', $schedule->examinees()->where('examinee_no', '000123')->value('fname'));
    }

    public function test_invalid_rows_are_skipped_and_reported(): void
    {
        $schedule = EnlookupSchedule::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->post("/enlookup/{$schedule->id}/import", ['csv_file' => $this->csv("lname,fname,mname,date_birth,examinee_no\nCruz,Juan,,1990-02-03,1\n,Ana,,1991-04-05,2\nReyes,Ben,,05/04/1991,3\n")])
            ->assertSessionHas('import', fn (array $report) => $report['imported'] === 1
                && $report['skipped'] === 2
                && $report['errors'][0] === 'Row 3: lname is empty'
                && str_contains($report['errors'][1], 'date_birth format'));

        $this->assertSame(1, $schedule->examinees()->count());
    }

    public function test_a_csv_missing_columns_or_without_valid_rows_saves_nothing(): void
    {
        $schedule = EnlookupSchedule::factory()->create();
        $this->actingAs(User::factory()->admin()->create());

        $this->post("/enlookup/{$schedule->id}/import", ['csv_file' => $this->csv("lname,fname\nCruz,Juan\n")])
            ->assertSessionHasErrors(['csv_file' => 'The CSV is missing required columns: mname, date_birth, examinee_no.']);
        $this->post("/enlookup/{$schedule->id}/import", ['csv_file' => $this->csv("lname,fname,mname,date_birth,examinee_no\n,,,,\n x,,,,\n")])
            ->assertSessionHasErrors('csv_file');

        $this->assertSame(0, $schedule->examinees()->count());
        $this->assertDatabaseCount('enlookup_import_logs', 0);
    }

    public function test_only_csv_files_are_accepted(): void
    {
        $schedule = EnlookupSchedule::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->post("/enlookup/{$schedule->id}/import", ['csv_file' => UploadedFile::fake()->createWithContent('examinees.pdf', 'x')])
            ->assertSessionHasErrors('csv_file');
    }

    public function test_the_examinee_list_searches_and_is_audited_once_per_visit(): void
    {
        $schedule = EnlookupSchedule::factory()->create();
        EnlookupExaminee::factory()->create(['schedule_id' => $schedule->id, 'lname' => 'Dela Cruz']);
        EnlookupExaminee::factory()->create(['schedule_id' => $schedule->id, 'lname' => 'Reyes']);
        $this->actingAs(User::factory()->admin()->create());

        $this->get("/enlookup/{$schedule->id}/examinees")->assertInertia(fn ($page) => $page->has('examinees.data', 2));
        $this->get("/enlookup/{$schedule->id}/examinees?search=Cruz")->assertInertia(fn ($page) => $page->has('examinees.data', 1));

        $this->assertSame(1, AuditLog::where('action', 'enlookup.examinees.viewed')->count());
    }

    public function test_a_user_cannot_change_enlookup(): void
    {
        $schedule = EnlookupSchedule::factory()->create();

        $this->actingAs(User::factory()->create());
        $this->post('/enlookup', ['exam_title' => 'x', 'exam_date' => '2026-11-15', 'status' => 'active'])->assertForbidden();
        $this->delete("/enlookup/{$schedule->id}")->assertForbidden();
        $this->get("/enlookup/{$schedule->id}/examinees")->assertForbidden();
    }
}
