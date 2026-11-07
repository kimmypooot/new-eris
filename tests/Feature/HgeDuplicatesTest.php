<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\HgeApplication;
use App\Models\HgeGraduate;
use App\Models\HgeRecycledGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HgeDuplicatesTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create();
    }

    private function copy(string $name, array $attributes = []): HgeGraduate
    {
        return HgeGraduate::factory()->create(['graduate_name' => $name, ...$attributes]);
    }

    public function test_names_that_match_after_punctuation_and_case_are_grouped_across_schools_and_years(): void
    {
        $this->copy('DELA CRUZ, JUAN', ['graduation_year' => 2024]);
        $this->copy('Dela Cruz Juan.', ['graduation_year' => 2025]);
        $this->copy('SANTOS, MARIA');

        $this->actingAs($this->admin)->get('/hge/duplicates')
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Duplicates/Index')
                ->where('totalGroups', 1)
                ->where('extraCopies', 1)
                ->has('groups.0.members', 2));
    }

    public function test_the_copy_with_a_filed_application_comes_first_then_the_oldest(): void
    {
        $oldest = $this->copy('DELA CRUZ, JUAN');
        $applied = $this->copy('DELA CRUZ, JUAN');
        $newest = $this->copy('DELA CRUZ, JUAN');
        HgeApplication::factory()->create(['graduate_id' => $applied->id]);

        $this->actingAs($this->admin)->get('/hge/duplicates')
            ->assertInertia(fn ($page) => $page
                ->where('groups.0.members.0.id', $applied->id)
                ->where('groups.0.members.0.has_applied', true)
                ->where('groups.0.members.1.id', $oldest->id)
                ->where('groups.0.members.2.id', $newest->id));
    }

    public function test_a_later_list_for_the_same_year_is_marked_with_its_dup_tag(): void
    {
        $first = HgeUpload::factory()->create(['stored_filename' => 'A_2025_1.pdf']);
        $second = HgeUpload::factory()->create(['stored_filename' => 'A_2025_dup01.pdf']);
        $this->copy('SAME, PERSON', ['upload_id' => $first->id, 'school_id' => $first->school_id]);
        $this->copy('SAME, PERSON', ['upload_id' => $second->id, 'school_id' => $second->school_id]);

        $this->actingAs($this->admin)->get('/hge/duplicates')
            ->assertInertia(fn ($page) => $page->where('groups.0.members.0.dup_tag', null)->where('groups.0.members.1.dup_tag', 'DUP01'));
    }

    public function test_the_filters_only_choose_which_groups_to_show_and_each_still_lists_every_copy(): void
    {
        $school = HgeSchool::factory()->create();
        $upload = HgeUpload::factory()->create(['school_id' => $school->id]);
        $this->copy('IN SCHOOL, ONE', ['upload_id' => $upload->id, 'school_id' => $school->id, 'graduation_year' => 2025]);
        $this->copy('IN SCHOOL, ONE', ['graduation_year' => 2020]);
        $this->copy('ELSEWHERE, ONE', ['graduation_year' => 2019]);
        $this->copy('ELSEWHERE, ONE', ['graduation_year' => 2019]);

        $this->actingAs($this->admin)->get("/hge/duplicates?school_id={$school->id}")
            ->assertInertia(fn ($page) => $page->where('totalGroups', 1)->has('groups.0.members', 2));
        $this->actingAs($this->admin)->get('/hge/duplicates?year=2020')->assertInertia(fn ($page) => $page->where('totalGroups', 1));
    }

    public function test_extra_copies_are_removed_to_the_recycle_bin_and_one_always_stays(): void
    {
        $keep = $this->copy('DUPLICATED, NAME');
        $extra = $this->copy('Duplicated Name');
        $extra->upload->update(['records_extracted' => 3]);

        $this->actingAs($this->admin)->delete('/hge/duplicates', ['ids' => [$extra->id], 'reason' => 'Same person on two lists'])->assertSessionHas('status');

        $this->assertDatabaseHas('hge_graduates', ['id' => $keep->id]);
        $this->assertDatabaseMissing('hge_graduates', ['id' => $extra->id]);
        $binned = HgeRecycledGraduate::firstOrFail();
        $this->assertSame('duplicate_cleanup', $binned->deleted_via);
        $this->assertSame('Same person on two lists', $binned->deleted_reason);
        $this->assertSame(2, $extra->upload->fresh()->records_extracted);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.duplicates.removed']);
    }

    public function test_removing_every_copy_of_a_name_is_refused(): void
    {
        $a = $this->copy('ONLY, TWO');
        $b = $this->copy('ONLY, TWO');

        $this->actingAs($this->admin)->delete('/hge/duplicates', ['ids' => [$a->id, $b->id], 'reason' => 'Oops'])->assertSessionHas('error', 'ONLY, TWO: at least one copy must be kept.');

        $this->assertSame(2, HgeGraduate::count());
        $this->assertSame(0, HgeRecycledGraduate::count());
    }

    public function test_a_copy_with_a_filed_application_is_never_removed(): void
    {
        $keeper = $this->copy('APPLIED, TWICE');
        $alsoApplied = $this->copy('APPLIED, TWICE');
        $this->copy('APPLIED, TWICE');
        HgeApplication::factory()->create(['graduate_id' => $keeper->id]);
        HgeApplication::factory()->create(['graduate_id' => $alsoApplied->id]);

        $this->actingAs($this->admin)->delete('/hge/duplicates', ['ids' => [$alsoApplied->id], 'reason' => 'Test run'])
            ->assertSessionHas('error', 'APPLIED, TWICE: This graduate has a filed application and cannot be removed.');

        $this->assertDatabaseHas('hge_graduates', ['id' => $alsoApplied->id]);
    }

    public function test_an_id_that_is_not_a_duplicate_is_skipped_and_a_reason_is_needed(): void
    {
        $this->copy('A, A');
        $lone = $this->copy('LONE, ONE');

        $this->actingAs($this->admin)->delete('/hge/duplicates', ['ids' => [$lone->id], 'reason' => 'Test run'])->assertSessionHas('error');
        $this->actingAs($this->admin)->delete('/hge/duplicates', ['ids' => [$lone->id], 'reason' => 'N/A'])->assertSessionHasErrors('reason');
        $this->actingAs($this->admin)->delete('/hge/duplicates', ['reason' => 'Test run'])->assertSessionHasErrors('ids');
        $this->assertDatabaseHas('hge_graduates', ['id' => $lone->id]);
    }

    public function test_only_an_administrator_sees_or_cleans_duplicates(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $record = $this->copy('A, A');

        $this->actingAs($user)->get('/hge/duplicates')->assertForbidden();
        $this->actingAs($user)->delete('/hge/duplicates', ['ids' => [$record->id], 'reason' => 'Test run'])->assertForbidden();
    }
}
