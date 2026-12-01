<?php

namespace App\Http\Controllers;

use App\Enums\ComexExamType;
use App\Enums\OnsaExam;
use App\Enums\ScheduleStatus;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use App\Models\CopiRecord;
use App\Models\EnlookupSchedule;
use App\Models\OnsaExaminee;
use BackedEnum;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * ERIS's summary for the IMIS Executive Dashboard: totals only, in the IMIS
 * summary feed format (version 1, ../new-imis docs/executive-feed.md). IMIS
 * calls it every 30 minutes with the key generated in IMIS as a bearer
 * token (IMIS_FEED_KEY). The figures are starters until management agrees
 * which ones to track.
 */
class ImisSummaryController extends Controller
{
    public function __invoke(Request $request): JsonResponse
    {
        $key = (string) config('services.imis.feed_key');
        abort_if($key === '', 404);
        abort_unless(hash_equals($key, (string) $request->bearerToken()), 401);

        $upcoming = ComexSchedule::query()->whereDate('exam_date', '>=', today());
        $upcomingIds = (clone $upcoming)->pluck('id');
        $nextSchedule = (clone $upcoming)->orderBy('exam_date')->first();
        $paid = ComexExaminee::query()->whereIn('schedule_id', $upcomingIds)->whereNotNull('or_no')->count();
        $pending = ComexExaminee::query()->whereIn('schedule_id', $upcomingIds)->whereNull('or_no')->count();

        return response()->json([
            'version' => 1,
            'generated_at' => now()->toIso8601String(),
            'metrics' => [
                [
                    'key' => 'comex.upcoming',
                    'label' => 'Upcoming COMEX exam dates',
                    'value' => $upcomingIds->count(),
                    'unit' => 'count',
                    'note' => $nextSchedule ? 'Next: '.$nextSchedule->exam_type->label().', '.$nextSchedule->exam_date->toFormattedDateString() : null,
                    'breakdown' => $this->breakdown(
                        DB::table('comex_schedules')->whereDate('exam_date', '>=', today())->selectRaw('exam_type, COUNT(*) as total')->groupBy('exam_type')->pluck('total', 'exam_type'),
                        ComexExamType::cases(),
                        fn (ComexExamType $type) => $type->label(),
                    ),
                ],
                [
                    'key' => 'comex.slots_left',
                    'label' => 'COMEX slots left',
                    'value' => max(0, (int) (clone $upcoming)->sum('total_slots') - $paid),
                    'unit' => 'count',
                ],
                [
                    'key' => 'comex.pending_payment',
                    'label' => 'COMEX examinees awaiting payment',
                    'value' => $pending,
                    'unit' => 'count',
                ],
                [
                    'key' => 'onsa.examinees',
                    'label' => 'ONSA examinees',
                    'value' => OnsaExaminee::count(),
                    'unit' => 'count',
                    'breakdown' => $this->breakdown(
                        DB::table('onsa_examinees')->selectRaw('exam, COUNT(*) as total')->groupBy('exam')->pluck('total', 'exam'),
                        OnsaExam::cases(),
                        fn (OnsaExam $exam) => $exam->label(),
                    ),
                ],
                [
                    'key' => 'enlookup.schedules_open',
                    'label' => 'ENLOOKUP schedules open',
                    'value' => EnlookupSchedule::query()->whereIn('status', [ScheduleStatus::Active, ScheduleStatus::Completed])->count(),
                    'unit' => 'count',
                ],
                [
                    'key' => 'copi.records',
                    'label' => 'COPI records',
                    'value' => CopiRecord::count(),
                    'unit' => 'count',
                ],
            ],
        ]);
    }

    /**
     * `$totals` is keyed by the enum's raw value (a plain query result, not
     * Eloquent-cast, so the keys are strings IMIS can safely count by).
     *
     * @template TEnum of BackedEnum
     *
     * @param  Collection<string, int>  $totals
     * @param  list<TEnum>  $cases
     * @param  (callable(TEnum): string)  $label
     * @return list<array{label: string, value: int}>
     */
    private function breakdown($totals, array $cases, callable $label): array
    {
        return array_map(fn (BackedEnum $case) => [
            'label' => $label($case),
            'value' => (int) ($totals[$case->value] ?? 0),
        ], $cases);
    }
}
