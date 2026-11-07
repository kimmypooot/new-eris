<?php

namespace Tests\Feature;

use App\Enums\GraduateSource;
use App\Enums\LatinHonor;
use App\Enums\UserRole;
use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use App\Support\Hge\DuplicateNames;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class HgeLookupTest extends TestCase
{
    use RefreshDatabase;

    private function user(): User
    {
        return User::factory()->create(['role' => UserRole::User]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function graduate(string $name, array $attributes = []): HgeGraduate
    {
        return HgeGraduate::factory()->create(['graduate_name' => $name, ...$attributes]);
    }

    public function test_a_user_can_search_by_name(): void
    {
        $this->graduate('DELA CRUZ, JUAN');
        $this->graduate('SANTOS, MARIA');

        $this->actingAs($this->user())->get('/hge/lookup?search=cruz')
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Lookup/Index')
                ->where('records.total', 1)
                ->where('records.data.0.graduate_name', 'DELA CRUZ, JUAN')
                ->where('canEdit', false));
    }

    public function test_it_filters_by_school_and_year(): void
    {
        $kept = $this->graduate('A, A', ['graduation_year' => 2024]);
        $this->graduate('B, B', ['graduation_year' => 2023]);
        HgeGraduate::factory()->create(['graduate_name' => 'C, C', 'graduation_year' => 2024]);

        $this->actingAs($this->user())->get("/hge/lookup?school_id={$kept->school_id}&year=2024")
            ->assertInertia(fn ($page) => $page->where('records.total', 1)->where('records.data.0.id', $kept->id));
    }

    public function test_a_row_shows_its_school_with_campus_and_its_application_status(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => 'ORMOC']);
        $upload = HgeUpload::factory()->create(['school_id' => $school->id]);
        $filed = $this->graduate('FILED, ONE', ['upload_id' => $upload->id]);
        $approved = $this->graduate('APPROVED, TWO', ['upload_id' => $upload->id]);
        $this->graduate('NONE, THREE', ['upload_id' => $upload->id]);
        HgeApplication::factory()->create(['graduate_id' => $filed->id]);
        HgeApplication::factory()->approved()->create(['graduate_id' => $approved->id]);

        $this->actingAs($this->user())->get('/hge/lookup?sort=name')
            ->assertInertia(fn ($page) => $page
                ->where('records.data.0.status', 'approved')
                ->where('records.data.1.status', 'processing')
                ->where('records.data.2.status', null)
                ->where('records.data.0.school', 'SAMPLE UNIVERSITY-ORMOC'));

        $this->actingAs($this->user())->get('/hge/lookup?status=pending')->assertInertia(fn ($page) => $page->where('records.total', 1));
        $this->actingAs($this->user())->get('/hge/lookup?status=approved')->assertInertia(fn ($page) => $page->where('records.total', 1));
    }

    public function test_column_filters_keep_the_ticked_values_and_blanks(): void
    {
        $this->graduate('A, A', ['latin_honor' => LatinHonor::SummaCumLaude]);
        $this->graduate('B, B', ['latin_honor' => LatinHonor::CumLaude]);
        $this->graduate('C, C', ['latin_honor' => LatinHonor::MagnaCumLaude, 'graduation_date' => null]);

        $honor = urlencode(json_encode(['honor' => ['SUMMA CUM LAUDE', 'CUM LAUDE']]));
        $blank = urlencode(json_encode(['graduated' => [null]]));

        $this->actingAs($this->user())->get("/hge/lookup?cf={$honor}")->assertInertia(fn ($page) => $page->where('records.total', 2));
        $this->actingAs($this->user())->get("/hge/lookup?cf={$blank}")->assertInertia(fn ($page) => $page->where('records.total', 1)->where('records.data.0.graduate_name', 'C, C'));
    }

    public function test_a_malformed_column_filter_is_ignored(): void
    {
        $this->graduate('A, A');

        $this->actingAs($this->user())->get('/hge/lookup?cf='.urlencode('{"nonsense":["x"],"honor":"bad"}'))
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('records.total', 1));
    }

    public function test_it_sorts_by_a_column_in_either_direction(): void
    {
        $this->graduate('ALPHA, A', ['latin_honor' => LatinHonor::CumLaude]);
        $this->graduate('BETA, B', ['latin_honor' => LatinHonor::SummaCumLaude]);

        $this->actingAs($this->user())->get('/hge/lookup?sort=honor&dir=desc')
            ->assertInertia(fn ($page) => $page->where('records.data.0.graduate_name', 'BETA, B'));
        $this->actingAs($this->user())->get('/hge/lookup?sort=name')
            ->assertInertia(fn ($page) => $page->where('records.data.0.graduate_name', 'ALPHA, A'));
    }

    public function test_the_value_list_ignores_the_columns_own_filter_but_not_the_others(): void
    {
        $this->graduate('A, A', ['latin_honor' => LatinHonor::CumLaude, 'graduation_year' => 2024]);
        $this->graduate('B, B', ['latin_honor' => LatinHonor::SummaCumLaude, 'graduation_year' => 2024]);
        $this->graduate('C, C', ['latin_honor' => LatinHonor::MagnaCumLaude, 'graduation_year' => 2020]);
        $own = urlencode(json_encode(['honor' => ['CUM LAUDE']]));

        $response = $this->actingAs($this->user())->getJson("/hge/lookup/column-values?column=honor&year=2024&cf={$own}")->assertOk();

        $this->assertSame(['CUM LAUDE', 'SUMMA CUM LAUDE'], array_column($response->json('values'), 'value'));
        $this->assertSame(0, $response->json('blank_count'));
    }

    public function test_the_value_list_counts_blanks_and_can_be_searched(): void
    {
        $this->graduate('A, A', ['course' => '']);
        $this->graduate('B, B', ['course' => 'BSIT']);
        $this->graduate('C, C', ['course' => 'BSCS']);

        $all = $this->actingAs($this->user())->getJson('/hge/lookup/column-values?column=course')->json();
        $found = $this->actingAs($this->user())->getJson('/hge/lookup/column-values?column=course&q=cs')->json();

        $this->assertSame(1, $all['blank_count']);
        $this->assertSame(['BSCS', 'BSIT'], array_column($all['values'], 'value'));
        $this->assertSame(['BSCS'], array_column($found['values'], 'value'));
    }

    public function test_an_unknown_column_is_not_found(): void
    {
        $this->actingAs($this->user())->getJson('/hge/lookup/column-values?column=password')->assertNotFound();
    }

    public function test_the_same_name_on_two_lists_is_flagged_as_a_duplicate(): void
    {
        $this->graduate('DELA CRUZ, JUAN');
        $this->graduate('Dela Cruz Juan.');
        $this->graduate('SANTOS, MARIA');

        $this->actingAs($this->user())->get('/hge/lookup?sort=name')
            ->assertInertia(fn ($page) => $page
                ->where('records.data.0.is_duplicate', true)
                ->where('records.data.1.is_duplicate', true)
                ->where('records.data.2.is_duplicate', false));

        $this->assertSame(DuplicateNames::key('Dela Cruz, Juan.'), DuplicateNames::key('DELA CRUZ JUAN'));
    }

    public function test_confirmed_duplicate_findings_show_a_count_and_tooltip(): void
    {
        $graduate = $this->graduate('ORIGINAL, ONE');
        DB::table('hge_duplicate_findings')->insert([
            'original_graduate_id' => $graduate->id, 'duplicate_name' => 'ORIGINAL, ONE', 'school' => 'OTHER SCHOOL', 'course' => 'BSIT',
            'graduation_year' => 2024, 'source_filename' => 'other.pdf', 'found_at' => now(),
        ]);

        $this->actingAs($this->user())->get('/hge/lookup')
            ->assertInertia(fn ($page) => $page->where('records.data.0.duplicate_findings', 1)->where('records.data.0.duplicate_tooltip', fn ($tip) => str_contains($tip, 'OTHER SCHOOL')));
    }

    public function test_searching_for_someone_is_audited_but_paging_through_all_is_not(): void
    {
        $this->graduate('A, A');
        $user = $this->user();

        $this->actingAs($user)->get('/hge/lookup')->assertOk();
        $this->assertDatabaseMissing('audit_logs', ['action' => 'hge.search']);

        $this->actingAs($user)->get('/hge/lookup?search=a')->assertOk();
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.search', 'user_id' => $user->id]);
    }

    public function test_a_user_cannot_edit_or_remove_a_record(): void
    {
        $graduate = $this->graduate('A, A');
        $user = $this->user();

        $this->actingAs($user)->put("/hge/lookup/{$graduate->id}", ['graduate_name' => 'B, B', 'course' => '', 'latin_honor' => 'CUM LAUDE', 'graduation_date' => '2024-05-01'])->assertForbidden();
        $this->actingAs($user)->delete("/hge/lookup/{$graduate->id}", ['reason' => 'Wrong list'])->assertForbidden();
        $this->assertSame('A, A', $graduate->fresh()->graduate_name);
    }

    public function test_an_admin_edits_a_record_and_the_year_follows_the_date(): void
    {
        $graduate = $this->graduate('A, A', ['graduation_year' => 2020, 'source' => GraduateSource::Ai]);

        $this->actingAs(User::factory()->admin()->create())
            ->put("/hge/lookup/{$graduate->id}", ['graduate_name' => ' Corrected, Name ', 'course' => 'BSIT', 'latin_honor' => 'MAGNA CUM LAUDE', 'graduation_date' => '2025-06-04', 'graduation_year' => '2020'])
            ->assertSessionDoesntHaveErrors();

        $graduate->refresh();
        $this->assertSame('Corrected, Name', $graduate->graduate_name);
        $this->assertSame(2025, $graduate->graduation_year);
        $this->assertSame(LatinHonor::MagnaCumLaude, $graduate->latin_honor);
        $this->assertSame(GraduateSource::Manual, $graduate->source);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.record.updated', 'subject_id' => $graduate->id]);
    }

    public function test_an_edit_without_a_date_needs_a_valid_year_and_honor(): void
    {
        $graduate = $this->graduate('A, A');
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->put("/hge/lookup/{$graduate->id}", ['graduate_name' => 'A, A', 'course' => '', 'latin_honor' => 'CUM LAUDE'])->assertSessionHasErrors('graduation_year');
        $this->actingAs($admin)->put("/hge/lookup/{$graduate->id}", ['graduate_name' => 'A, A', 'course' => '', 'latin_honor' => 'HONORABLE', 'graduation_year' => 2024])->assertSessionHasErrors('latin_honor');
        $this->actingAs($admin)->put("/hge/lookup/{$graduate->id}", ['graduate_name' => '', 'course' => '', 'latin_honor' => 'CUM LAUDE', 'graduation_year' => 2024])->assertSessionHasErrors('graduate_name');
    }

    public function test_removing_a_record_needs_a_proper_reason_and_goes_to_the_recycle_bin(): void
    {
        $graduate = $this->graduate('A, A');
        $graduate->upload->update(['records_extracted' => 5]);
        $admin = User::factory()->admin()->create();

        foreach (['', 'N/A', '-', '12345'] as $bad) {
            $this->actingAs($admin)->delete("/hge/lookup/{$graduate->id}", ['reason' => $bad])->assertSessionHasErrors('reason');
        }
        $this->assertDatabaseHas('hge_graduates', ['id' => $graduate->id]);

        $this->actingAs($admin)->delete("/hge/lookup/{$graduate->id}", ['reason' => 'Listed under the wrong school'])->assertSessionHas('status');

        $this->assertDatabaseMissing('hge_graduates', ['id' => $graduate->id]);
        $binned = HgeRecycledGraduate::firstOrFail();
        $this->assertSame($graduate->id, $binned->original_id);
        $this->assertSame('Listed under the wrong school', $binned->deleted_reason);
        $this->assertSame('manual', $binned->deleted_via);
        $this->assertSame($admin->id, $binned->deleted_by);
        $this->assertSame(4, $graduate->upload->fresh()->records_extracted);
    }

    public function test_a_graduate_with_a_filed_application_cannot_be_removed(): void
    {
        $application = HgeApplication::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->delete("/hge/lookup/{$application->graduate_id}", ['reason' => 'Mistake'])
            ->assertSessionHas('error');

        $this->assertDatabaseHas('hge_graduates', ['id' => $application->graduate_id]);
        $this->assertSame(0, HgeRecycledGraduate::count());
    }

    public function test_the_lookup_needs_a_signed_in_user(): void
    {
        $this->get('/hge/lookup')->assertRedirect('/login');
        $this->getJson('/hge/lookup/column-values?column=honor')->assertUnauthorized();
    }
}
