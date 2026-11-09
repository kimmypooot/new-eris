<?php

namespace Tests\Feature;

use App\Enums\OnsaExam;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use App\Models\CopiRecord;
use App\Models\EnlookupSchedule;
use App\Models\OnsaExaminee;
use App\Models\SpelsEligible;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @return array<string, int>
     */
    private function tileValues(User $user): array
    {
        $values = [];

        $this->actingAs($user)->get('/dashboard')->assertInertia(function ($page) use (&$values) {
            $values = collect($page->toArray()['props']['metrics'])->pluck('value', 'key')->all();

            return $page;
        });

        return $values;
    }

    public function test_the_tiles_count_the_upcoming_comex_the_slots_and_the_other_modules(): void
    {
        $soon = ComexSchedule::factory()->create(['total_slots' => 10]);
        ComexExaminee::factory()->paid()->count(3)->create(['schedule_id' => $soon->id]);
        ComexExaminee::factory()->count(2)->create(['schedule_id' => $soon->id]);
        $past = ComexSchedule::factory()->past()->create();
        ComexExaminee::factory()->paid()->create(['schedule_id' => $past->id]);
        OnsaExaminee::factory()->count(4)->create(['exam' => OnsaExam::Foe]);
        CopiRecord::factory()->count(2)->create();
        SpelsEligible::factory()->count(5)->create();
        Storage::fake('greencards');
        Storage::disk('greencards')->put('A, B C..jpg', 'x');
        Storage::disk('greencards')->put('D, E F..jpg', 'x');
        EnlookupSchedule::factory()->create();
        EnlookupSchedule::factory()->create(['status' => 'cancelled']);

        $this->assertSame([
            'upcoming_comex' => 1,
            'comex_slots_left' => 7,
            'comex_pending' => 2,
            'onsa_examinees' => 4,
            'spels_eligibles' => 5,
            'greencards' => 2,
            'copi_records' => 2,
            'enlookup_schedules' => 1,
        ], $this->tileValues(User::factory()->admin()->create()));
    }

    public function test_the_banner_shortcuts_follow_the_role(): void
    {
        $labels = fn (User $user) => collect($this->actingAs($user)->get('/dashboard')->inertiaProps('quickActions'))->pluck('label')->all();

        $this->assertSame(['COMEX Schedules', 'List of Eligibles', 'Import ONSA'], $labels(User::factory()->create()));
        $this->assertSame(['COMEX Schedules', 'List of Eligibles', 'Import ONSA', 'ENLOOKUP'], $labels(User::factory()->admin()->create()));
    }

    public function test_a_user_sees_only_the_tiles_of_pages_they_can_open(): void
    {
        $this->assertSame(['upcoming_comex', 'comex_slots_left', 'comex_pending', 'onsa_examinees', 'spels_eligibles', 'greencards'], array_keys($this->tileValues(User::factory()->create())));
    }

    public function test_the_upcoming_comex_bars_show_the_next_dates_in_order(): void
    {
        $later = ComexSchedule::factory()->create(['exam_date' => now()->addDays(20)->toDateString(), 'total_slots' => 5]);
        $sooner = ComexSchedule::factory()->create(['exam_date' => now()->addDays(5)->toDateString(), 'total_slots' => 8]);
        ComexSchedule::factory()->past()->create();
        ComexExaminee::factory()->paid()->count(2)->create(['schedule_id' => $sooner->id]);
        ComexExaminee::factory()->create(['schedule_id' => $sooner->id]);

        $this->actingAs(User::factory()->create())->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->has('comex', 2)
                ->where('comex.0.id', $sooner->id)
                ->where('comex.0.paid', 2)
                ->where('comex.0.pending', 1)
                ->where('comex.0.available', 6)
                ->where('comex.1.id', $later->id));
    }

    public function test_the_modules_are_grouped_under_the_sidebar_headings_and_the_backup_link_follows_the_role(): void
    {
        $this->actingAs(User::factory()->admin()->create())->get('/dashboard')
            ->assertInertia(fn ($page) => $page
                ->where('sections.0.heading', 'Administration')
                ->where('sections.0.cards.0.title', 'Feature Settings')
                ->where('sections.1.heading', 'Special Eligibility Management')
                ->where('sections.2.heading', 'Services Management')
                ->where('backupHref', '/spels-database/backup'));
    }
}
