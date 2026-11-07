<?php

namespace Tests\Feature;

use App\Enums\Eligibility;
use App\Models\AuditLog;
use App\Models\SpelsEligible;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SpelsTest extends TestCase
{
    use RefreshDatabase;

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('eligibles.csv', $content);
    }

    public function test_the_pages_need_a_sign_in_and_open_to_both_roles(): void
    {
        $this->get('/spels-database')->assertRedirect('/login');

        foreach ([User::factory()->create(), User::factory()->admin()->create()] as $user) {
            $this->actingAs($user);
            $this->get('/spels-database')->assertOk();
            $this->get('/spels-database/import')->assertOk();
            $this->get('/spels-database/backup')->assertOk();
        }
    }

    public function test_the_list_is_empty_until_an_eligibility_is_chosen_then_searches_and_is_audited_once(): void
    {
        SpelsEligible::factory()->create(['eligibility' => Eligibility::HonorGraduate, 'lname' => 'Cruz']);
        SpelsEligible::factory()->create(['eligibility' => Eligibility::HonorGraduate, 'lname' => 'Reyes']);
        SpelsEligible::factory()->create(['eligibility' => Eligibility::Edp, 'lname' => 'Santos']);
        $this->actingAs(User::factory()->create());

        $this->get('/spels-database')->assertInertia(fn ($page) => $page->component('Spels/Index')->where('eligibles', null)->has('eligibilities', 10));
        $this->get('/spels-database?eligibility=hge')->assertInertia(fn ($page) => $page->has('eligibles.data', 2));
        $this->get('/spels-database?eligibility=hge&search=Cruz')->assertInertia(fn ($page) => $page->has('eligibles.data', 1)->where('eligibles.data.0.lname', 'Cruz'));
        $this->get('/spels-database?eligibility=nope')->assertInertia(fn ($page) => $page->where('eligibles', null));

        $this->assertSame(1, AuditLog::where('action', 'spels.eligibles.viewed')->count());
    }

    public function test_a_headerless_positional_csv_is_imported_and_a_repeat_updates(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/spels-database/import/hge', ['csv_file' => $this->csv("1001,2024-03-15,03/16/2024,Pe\xF1a,Juan,Cruz,JR,1990-02-03,Tacloban\n1002,Mar 15 2024,,Reyes,Ana,,,,\n")])->assertSessionHasNoErrors();

        $this->assertSame(2, SpelsEligible::where('eligibility', 'hge')->count());
        $juan = SpelsEligible::where('certno', '1001')->sole();
        $this->assertSame('Peña', $juan->lname);
        $this->assertSame('2024-03-15', $juan->issue_date->toDateString());
        $this->assertSame('2024-03-16', $juan->eff_date->toDateString());
        $this->assertSame('1990-02-03', $juan->birth_date->toDateString());
        $this->assertNull(SpelsEligible::where('certno', '1002')->value('eff_date'));

        $this->post('/spels-database/import/hge', ['csv_file' => $this->csv("certno,issue,eff,lname,fname\n1001,2024-03-15,2024-03-16,Peña,Juan Carlos,,,,\n")]);

        $this->assertSame(2, SpelsEligible::where('eligibility', 'hge')->count());
        $this->assertSame('Juan Carlos', SpelsEligible::where('certno', '1001')->value('fname'));
    }

    public function test_the_same_certificate_in_another_eligibility_is_a_different_record(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/spels-database/import/hge', ['csv_file' => $this->csv("1,,,Cruz,Juan,,,,\n")]);
        $this->post('/spels-database/import/boe', ['csv_file' => $this->csv("1,,,Cruz,Juan,,,,\n")]);

        $this->assertSame(2, SpelsEligible::count());
    }

    public function test_bad_rows_are_skipped_and_reported(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/spels-database/import/hge', ['csv_file' => $this->csv("1,2024-03-15,,Cruz,Juan,,,,\n,2024-03-15,,Reyes,Ana,,,,\n3,not a date,,Lim,Ben,,,,\n4,,,,Eva,,,,\n")])
            ->assertSessionHas('import', fn (array $report) => $report['imported'] === 1
                && $report['skipped'] === 3
                && in_array('Row 2: certificate number is empty', $report['errors'], true)
                && in_array('Row 3: date granted is not a date', $report['errors'], true)
                && in_array('Row 4: last name is empty', $report['errors'], true));
    }

    public function test_an_unknown_eligibility_a_non_csv_or_an_empty_file_is_refused(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/spels-database/import/nope', ['csv_file' => $this->csv("1,,,Cruz,Juan,,,,\n")])->assertNotFound();
        $this->post('/spels-database/import/hge', ['csv_file' => UploadedFile::fake()->createWithContent('x.pdf', 'x')])->assertSessionHasErrors('csv_file');
        $this->post('/spels-database/import/hge', ['csv_file' => $this->csv(",,,,,,,,\n")])->assertSessionHasErrors('csv_file');
        $this->assertSame(0, SpelsEligible::count());
    }

    public function test_only_an_admin_can_delete_all_of_an_eligibility(): void
    {
        SpelsEligible::factory()->count(2)->create(['eligibility' => Eligibility::HonorGraduate]);
        SpelsEligible::factory()->create(['eligibility' => Eligibility::Edp]);

        $this->actingAs(User::factory()->create())->delete('/spels-database/import/hge')->assertForbidden();
        $this->assertSame(3, SpelsEligible::count());

        $this->actingAs(User::factory()->admin()->create())->delete('/spels-database/import/hge')->assertSessionHas('status');
        $this->assertSame(1, SpelsEligible::count());
        $this->assertTrue(AuditLog::where('action', 'spels.eligibles.deleted_all')->exists());
    }

    public function test_the_import_page_counts_each_eligibility_and_says_who_may_delete(): void
    {
        SpelsEligible::factory()->count(3)->create(['eligibility' => Eligibility::Edp]);

        $this->actingAs(User::factory()->create())->get('/spels-database/import')
            ->assertInertia(fn ($page) => $page->where('eligibilities.6.value', 'edp')->where('eligibilities.6.count', 3)->where('canDelete', false));
        $this->actingAs(User::factory()->admin()->create())->get('/spels-database/import')->assertInertia(fn ($page) => $page->where('canDelete', true));
    }

    public function test_a_backup_is_a_zip_with_a_csv_per_eligibility_that_can_be_downloaded_and_deleted(): void
    {
        Storage::fake('local');
        SpelsEligible::factory()->create(['eligibility' => Eligibility::HonorGraduate, 'certno' => '777', 'lname' => 'Dela Cruz']);
        $this->actingAs(User::factory()->create());

        $this->post('/spels-database/backup')->assertSessionHas('status');

        $name = basename(Storage::files('spels-backups')[0]);
        $this->assertMatchesRegularExpression('/^spels-backup-\d{8}-\d{6}\.zip$/', $name);
        $zip = new \ZipArchive;
        $zip->open(Storage::path("spels-backups/{$name}"));
        $this->assertSame(10, $zip->numFiles);
        $this->assertStringContainsString('Dela Cruz', $zip->getFromName('hge.csv'));
        $zip->close();

        $this->get('/spels-database/backup')->assertInertia(fn ($page) => $page->has('backups', 1)->where('backups.0.name', $name));
        $this->get("/spels-database/backup/{$name}")->assertOk()->assertDownload($name);

        $this->delete("/spels-database/backup/{$name}");
        $this->assertSame([], Storage::files('spels-backups'));
        $this->assertSame(['spels.backup.created', 'spels.backup.downloaded', 'spels.backup.deleted'], AuditLog::where('action', 'like', 'spels.backup.%')->orderBy('id')->pluck('action')->all());
    }

    public function test_a_backup_name_cannot_reach_other_files(): void
    {
        Storage::fake('local');
        Storage::put('secret.txt', 'x');
        $this->actingAs(User::factory()->create());

        $this->get('/spels-database/backup/..%2Fsecret.txt')->assertNotFound();
        $this->get('/spels-database/backup/secret.txt')->assertNotFound();
        $this->delete('/spels-database/backup/secret.txt')->assertNotFound();
        Storage::assertExists('secret.txt');
    }
}
