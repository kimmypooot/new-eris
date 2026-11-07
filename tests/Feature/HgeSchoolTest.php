<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\HgeGraduate;
use App\Models\HgeRecycleItem;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HgeSchoolTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_adds_a_school_in_upper_case(): void
    {
        $this->actingAs(User::factory()->admin()->create())
            ->post('/hge/schools', ['school_name' => ' sample university ', 'campus' => 'main', 'address' => 'tacloban city'])
            ->assertRedirect();

        $this->assertDatabaseHas('hge_schools', ['school_name' => 'SAMPLE UNIVERSITY', 'campus' => 'MAIN', 'address' => 'TACLOBAN CITY']);
        $this->assertDatabaseHas('audit_logs', ['action' => 'hge.school.created']);
    }

    public function test_a_school_and_campus_pair_exists_only_once(): void
    {
        HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => 'MAIN']);
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->post('/hge/schools', ['school_name' => 'Sample University', 'campus' => 'Main', 'address' => 'X'])
            ->assertSessionHasErrors('school_name');
        $this->actingAs($admin)->post('/hge/schools', ['school_name' => 'Sample University', 'campus' => 'Ormoc', 'address' => 'X'])
            ->assertSessionDoesntHaveErrors();
        $this->assertSame(2, HgeSchool::count());
    }

    public function test_editing_a_school_may_keep_its_own_name(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'SAMPLE UNIVERSITY', 'campus' => '']);

        $this->actingAs(User::factory()->admin()->create())
            ->put("/hge/schools/{$school->id}", ['school_name' => 'Sample University', 'campus' => '', 'address' => 'New address'])
            ->assertSessionDoesntHaveErrors();

        $this->assertSame('NEW ADDRESS', $school->fresh()->address);
    }

    public function test_a_school_can_be_disabled_and_enabled(): void
    {
        $school = HgeSchool::factory()->create();
        $admin = User::factory()->admin()->create();

        $this->actingAs($admin)->patch("/hge/schools/{$school->id}/status");
        $this->assertSame('disabled', $school->fresh()->status);

        $this->actingAs($admin)->patch("/hge/schools/{$school->id}/status");
        $this->assertSame('active', $school->fresh()->status);
    }

    public function test_a_school_with_uploads_cannot_be_removed(): void
    {
        $upload = HgeUpload::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->delete("/hge/schools/{$upload->school_id}")
            ->assertSessionHas('error');

        $this->assertDatabaseHas('hge_schools', ['id' => $upload->school_id]);
        $this->assertSame(0, HgeRecycleItem::count());
    }

    public function test_an_empty_school_moves_to_the_recycle_bin(): void
    {
        $school = HgeSchool::factory()->create(['school_name' => 'EMPTY COLLEGE', 'campus' => '']);

        $this->actingAs(User::factory()->admin()->create())->delete("/hge/schools/{$school->id}")->assertSessionHas('status');

        $this->assertDatabaseMissing('hge_schools', ['id' => $school->id]);
        $item = HgeRecycleItem::firstOrFail();
        $this->assertSame('school', $item->item_type);
        $this->assertSame($school->id, $item->original_id);
        $this->assertSame('EMPTY COLLEGE', $item->payload['school']['school_name']);
        $this->assertSame(1, AuditLog::where('action', 'hge.school.removed')->count());
    }

    public function test_the_page_lists_schools_with_their_counts(): void
    {
        HgeGraduate::factory()->create();

        $this->actingAs(User::factory()->admin()->create())
            ->get('/hge/schools')
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Schools/Index')
                ->where('schools.0.uploads_count', 1)
                ->where('schools.0.graduates_count', 1));
    }

    public function test_a_user_cannot_manage_schools(): void
    {
        $user = User::factory()->create(['role' => UserRole::User]);
        $school = HgeSchool::factory()->create();

        $this->actingAs($user)->get('/hge/schools')->assertForbidden();
        $this->actingAs($user)->post('/hge/schools', ['school_name' => 'X', 'campus' => '', 'address' => 'Y'])->assertForbidden();
        $this->actingAs($user)->delete("/hge/schools/{$school->id}")->assertForbidden();
    }
}
