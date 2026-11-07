<?php

namespace Tests\Feature;

use App\Enums\OnsaExam;
use App\Models\OnsaExaminee;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class OnsaTest extends TestCase
{
    use RefreshDatabase;

    private function csv(string $content): UploadedFile
    {
        return UploadedFile::fake()->createWithContent('onsa.csv', $content);
    }

    public function test_the_list_is_empty_until_an_examination_is_chosen(): void
    {
        OnsaExaminee::factory()->create();

        $this->actingAs(User::factory()->create())->get('/onsa')
            ->assertInertia(fn ($page) => $page->component('Onsa/Index')->where('examinees', null)->has('exams', 5));
    }

    public function test_the_list_shows_one_examination_with_padded_numbers(): void
    {
        OnsaExaminee::factory()->create(['exam' => OnsaExam::Professional, 'examinee_no' => '356', 'room_no' => '5', 'lname' => 'Cruz']);
        OnsaExaminee::factory()->create(['exam' => OnsaExam::Foe, 'examinee_no' => '1']);

        $this->actingAs(User::factory()->create())->get('/onsa?exam=prof')
            ->assertInertia(fn ($page) => $page
                ->has('examinees.data', 1)
                ->where('examinees.data.0.examinee_no', '000356')
                ->where('examinees.data.0.room_no', '005'));

        $this->get('/onsa?exam=prof&search=nobody')->assertInertia(fn ($page) => $page->has('examinees.data', 0));
    }

    public function test_a_headerless_positional_csv_is_imported_and_a_repeat_updates(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/onsa/import/prof', ['csv_file' => $this->csv("356,Pe\xF1a,Juan,JR,Cruz,C,Tacloban NHS,5,1990-02-03,Tacloban,M\n357,Reyes,Ana,,,,,,,,\n")])->assertSessionHasNoErrors();

        $this->assertSame(2, OnsaExaminee::where('exam', 'prof')->count());
        $this->assertSame('Peña', OnsaExaminee::where('examinee_no', '356')->value('lname'));

        $this->post('/onsa/import/prof', ['csv_file' => $this->csv("examinee_no,lname,fname\n356,Peña,Juan Carlos\n")]);

        $this->assertSame(2, OnsaExaminee::where('exam', 'prof')->count());
        $this->assertSame('Juan Carlos', OnsaExaminee::where('examinee_no', '356')->value('fname'));
        // A re-import replaces the whole row, so columns the new CSV leaves out are cleared.
        $this->assertNull(OnsaExaminee::where('examinee_no', '356')->value('school'));
    }

    public function test_the_same_number_in_another_examination_is_a_different_examinee(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/onsa/import/prof', ['csv_file' => $this->csv("1,Cruz,Juan\n")]);
        $this->post('/onsa/import/foe', ['csv_file' => $this->csv("1,Cruz,Juan\n")]);

        $this->assertSame(2, OnsaExaminee::count());
    }

    public function test_rows_missing_a_number_or_name_are_skipped_and_reported(): void
    {
        $this->actingAs(User::factory()->create())
            ->post('/onsa/import/prof', ['csv_file' => $this->csv("1,Cruz,Juan\n,Reyes,Ana\n3,,Ben\n")])
            ->assertSessionHas('import', fn (array $report) => $report['imported'] === 1 && $report['skipped'] === 2);
    }

    public function test_an_unknown_examination_or_a_non_csv_is_refused(): void
    {
        $this->actingAs(User::factory()->create());

        $this->post('/onsa/import/nope', ['csv_file' => $this->csv("1,Cruz,Juan\n")])->assertNotFound();
        $this->post('/onsa/import/prof', ['csv_file' => UploadedFile::fake()->createWithContent('x.pdf', 'x')])->assertSessionHasErrors('csv_file');
    }

    public function test_the_import_page_counts_examinees_per_examination(): void
    {
        OnsaExaminee::factory()->count(2)->create(['exam' => OnsaExam::Poe]);

        $this->actingAs(User::factory()->admin()->create())->get('/onsa/import')
            ->assertInertia(fn ($page) => $page->component('Onsa/Import')->where('counts.poe', 2));
    }

    public function test_onsa_needs_a_signed_in_user(): void
    {
        $this->get('/onsa')->assertRedirect('/login');
    }
}
