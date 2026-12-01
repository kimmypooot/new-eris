<?php

namespace Tests\Feature;

use App\Enums\ComexExamType;
use App\Enums\OnsaExam;
use App\Enums\ScheduleStatus;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use App\Models\CopiRecord;
use App\Models\EnlookupSchedule;
use App\Models\OnsaExaminee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ImisSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_feed_is_off_without_a_key_and_refuses_a_wrong_one(): void
    {
        config(['services.imis.feed_key' => null]);
        $this->getJson('/api/imis/summary')->assertNotFound();

        config(['services.imis.feed_key' => 'secret']);
        $this->getJson('/api/imis/summary', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
    }

    public function test_the_feed_reports_totals_in_the_imis_format(): void
    {
        Carbon::setTestNow('2026-10-08 09:00:00');
        config(['services.imis.feed_key' => 'secret']);

        $professional = ComexSchedule::factory()->create(['exam_date' => '2026-10-20', 'exam_type' => ComexExamType::Professional, 'total_slots' => 10]);
        $subprofessional = ComexSchedule::factory()->create(['exam_date' => '2026-10-15', 'exam_type' => ComexExamType::Subprofessional, 'total_slots' => 5]);
        ComexSchedule::factory()->create(['exam_date' => '2026-09-01']);
        ComexExaminee::factory()->paid()->for($professional, 'schedule')->create();
        ComexExaminee::factory()->count(2)->for($professional, 'schedule')->create();
        ComexExaminee::factory()->for($subprofessional, 'schedule')->create();

        OnsaExaminee::factory()->count(2)->create(['exam' => OnsaExam::Professional]);
        OnsaExaminee::factory()->create(['exam' => OnsaExam::Foe]);

        EnlookupSchedule::factory()->create(['status' => ScheduleStatus::Active]);
        EnlookupSchedule::factory()->create(['status' => ScheduleStatus::Cancelled]);

        CopiRecord::factory()->count(3)->create();

        $response = $this->getJson('/api/imis/summary', ['Authorization' => 'Bearer secret'])
            ->assertOk()
            ->assertJsonPath('version', 1);

        $metrics = collect($response->json('metrics'))->keyBy('key');

        $this->assertSame(2, $metrics['comex.upcoming']['value']);
        $this->assertStringContainsString('Subprofessional', $metrics['comex.upcoming']['note']);
        $this->assertSame(
            ['Professional' => 1, 'Subprofessional' => 1],
            collect($metrics['comex.upcoming']['breakdown'])->pluck('value', 'label')->all(),
        );
        $this->assertSame(15 - 1, $metrics['comex.slots_left']['value']);
        $this->assertSame(3, $metrics['comex.pending_payment']['value']);
        $this->assertSame(3, $metrics['onsa.examinees']['value']);
        $this->assertSame(1, $metrics['enlookup.schedules_open']['value']);
        $this->assertSame(3, $metrics['copi.records']['value']);
    }
}
