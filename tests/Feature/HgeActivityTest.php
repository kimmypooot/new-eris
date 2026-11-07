<?php

namespace Tests\Feature;

use App\Enums\UserRole;
use App\Models\AuditLog;
use App\Models\User;
use App\Support\Hge\ActivityLogSearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HgeActivityTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->admin = User::factory()->admin()->create(['name' => 'Ada Admin']);
    }

    private function log(string $action, ?User $user = null, array $after = [], ?string $at = null): AuditLog
    {
        $log = AuditLog::create(['user_id' => $user?->id, 'action' => $action, 'after' => $after ?: null]);
        $at && $log->forceFill(['created_at' => $at])->save();

        return $log;
    }

    public function test_only_the_hge_part_of_the_audit_log_is_listed_newest_first(): void
    {
        $this->log('copi.created', $this->admin);
        $this->log('hge.school.created', $this->admin, ['school_name' => 'SAMPLE UNIVERSITY'], '2026-11-01 08:00:00');
        $this->log('hge.record.removed', $this->admin, ['reason' => 'Listed twice'], '2026-11-02 09:30:00');

        $this->actingAs($this->admin)->get('/hge/activity-log')
            ->assertInertia(fn ($page) => $page
                ->component('Hge/Activity/Index')
                ->where('entries.total', 2)
                ->where('entries.data.0.label', 'Record removed')
                ->where('entries.data.0.user', 'Ada Admin')
                ->where('entries.data.0.details', 'reason: Listed twice')
                ->where('entries.data.1.details', 'school name: SAMPLE UNIVERSITY'));
    }

    public function test_entries_carried_over_from_the_old_system_read_like_new_ones(): void
    {
        $this->log('hge.pdf_upload', $this->admin, ['details' => 'file=list.pdf, school=SAMPLE']);
        $this->log('hge.login', null, ['details' => null]);

        $entries = $this->actingAs($this->admin)->get('/hge/activity-log')->viewData('page')['props']['entries']['data'];

        $this->assertSame('file=list.pdf, school=SAMPLE', collect($entries)->firstWhere('action', 'hge.pdf_upload')['details']);
        $this->assertSame('Pdf upload', ActivityLogSearch::label('hge.pdf_upload'));
        $this->assertSame('Application filed', ActivityLogSearch::label('hge.application.filed'));
        $this->assertSame('', collect($entries)->firstWhere('action', 'hge.login')['details']);
    }

    public function test_it_filters_by_person_action_and_date_range(): void
    {
        $other = User::factory()->create(['name' => 'Bea Staff', 'role' => UserRole::User]);
        $this->log('hge.search', $other, [], '2026-10-01 10:00:00');
        $this->log('hge.search', $this->admin, [], '2026-10-15 10:00:00');
        $this->log('hge.school.created', $this->admin, [], '2026-10-20 10:00:00');
        $get = fn (string $query) => $this->actingAs($this->admin)->get("/hge/activity-log?{$query}")->viewData('page')['props']['entries']['total'];

        $this->assertSame(3, $get(''));
        $this->assertSame(1, $get("user_id={$other->id}"));
        $this->assertSame(2, $get('action=hge.search'));
        $this->assertSame(2, $get('date_from=2026-10-10'));
        $this->assertSame(2, $get('date_to=2026-10-15'));
        $this->assertSame(1, $get('date_from=2026-10-10&date_to=2026-10-16'));
        $this->assertSame(3, $get('date_from=not-a-date'));
    }

    public function test_the_filter_lists_hold_the_actions_and_people_that_appear(): void
    {
        $other = User::factory()->create(['name' => 'Bea Staff']);
        $this->log('hge.search', $other);
        $this->log('hge.search', $this->admin);
        $this->log('hge.school.created', $this->admin);
        $this->log('copi.created', User::factory()->create(['name' => 'Not In HGE']));

        $this->actingAs($this->admin)->get('/hge/activity-log')
            ->assertInertia(fn ($page) => $page
                ->where('actions', [['value' => 'hge.school.created', 'label' => 'School created'], ['value' => 'hge.search', 'label' => 'Search']])
                ->where('users', [['value' => $this->admin->id, 'label' => 'Ada Admin'], ['value' => $other->id, 'label' => 'Bea Staff']]));
    }

    public function test_long_details_are_cut_short_and_nested_facts_are_readable(): void
    {
        $this->log('hge.records.removed', $this->admin, ['removals' => [['name' => 'A, A', 'reason' => str_repeat('long ', 100)]]]);

        $details = $this->actingAs($this->admin)->get('/hge/activity-log')->viewData('page')['props']['entries']['data'][0]['details'];

        $this->assertLessThanOrEqual(300, mb_strlen($details));
        $this->assertStringStartsWith('removals: [{"name":"A, A"', $details);
    }

    public function test_only_an_administrator_reads_the_log(): void
    {
        $this->actingAs(User::factory()->create(['role' => UserRole::User]))->get('/hge/activity-log')->assertForbidden();
    }
}
