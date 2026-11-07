<?php

namespace App\Support;

use App\Enums\ScheduleStatus;
use App\Enums\UserRole;
use App\Models\ComexExaminee;
use App\Models\ComexSchedule;
use App\Models\CopiRecord;
use App\Models\EnlookupSchedule;
use App\Models\OnsaExaminee;
use App\Models\SpelsEligible;
use App\Support\GreenCards\GreenCards;

/**
 * The figures on the ERIS dashboard, as the legacy dashboard's "Key Metrics"
 * and then some: a tile is shown only when the role can open the page it links
 * to. Figures of modules not ported yet (test administrators) are not here; they join when their module does.
 */
class DashboardMetrics
{
    /**
     * The shortcuts in the welcome banner: the everyday jobs, for the pages the role can open.
     *
     * @return list<array{label: string, href: string, icon: string}>
     */
    public static function quickActions(UserRole $role): array
    {
        $actions = [
            ['module' => 'comex.schedules', 'label' => 'COMEX Schedules', 'href' => '/comex/schedules', 'icon' => 'calendar'],
            ['module' => 'spels.list', 'label' => 'List of Eligibles', 'href' => '/spels-database', 'icon' => 'users'],
            ['module' => 'onsa.import', 'label' => 'Import ONSA', 'href' => '/onsa/import', 'icon' => 'upload'],
            ['module' => 'enlookup', 'label' => 'ENLOOKUP', 'href' => '/enlookup', 'icon' => 'search'],
        ];

        return array_values(array_map(
            fn (array $action) => array_diff_key($action, ['module' => true]),
            array_filter($actions, fn (array $action) => Modules::allows($role, $action['module'])),
        ));
    }

    /**
     * @return list<array{key: string, label: string, value: int, icon: string, tone: string, href: string}>
     */
    public static function tiles(UserRole $role): array
    {
        $upcoming = ComexSchedule::query()->whereDate('exam_date', '>=', today());
        $upcomingIds = (clone $upcoming)->pluck('id');
        $paid = ComexExaminee::query()->whereIn('schedule_id', $upcomingIds)->whereNotNull('or_no')->count();
        $pending = ComexExaminee::query()->whereIn('schedule_id', $upcomingIds)->whereNull('or_no')->count();

        $tiles = [
            ['module' => 'comex.schedules', 'key' => 'upcoming_comex', 'label' => 'Upcoming COMEX', 'value' => $upcomingIds->count(), 'icon' => 'calendar', 'tone' => 'danger', 'href' => '/comex/schedules'],
            ['module' => 'comex.schedules', 'key' => 'comex_slots_left', 'label' => 'COMEX Slots Left', 'value' => max(0, (int) (clone $upcoming)->sum('total_slots') - $paid), 'icon' => 'checkCircle', 'tone' => 'success', 'href' => '/comex/schedules'],
            ['module' => 'comex.schedules', 'key' => 'comex_pending', 'label' => 'COMEX Awaiting Payment', 'value' => $pending, 'icon' => 'clock', 'tone' => 'warning', 'href' => '/comex/schedules'],
            ['module' => 'onsa.list', 'key' => 'onsa_examinees', 'label' => 'ONSA Examinees', 'value' => OnsaExaminee::count(), 'icon' => 'users', 'tone' => 'primary', 'href' => '/onsa'],
            ['module' => 'spels.list', 'key' => 'spels_eligibles', 'label' => 'Special Eligibles', 'value' => SpelsEligible::count(), 'icon' => 'checkCircle', 'tone' => 'success', 'href' => '/spels-database'],
            ['module' => 'greencard', 'key' => 'greencards', 'label' => 'Green Cards', 'value' => app(GreenCards::class)->count(), 'icon' => 'clipboard', 'tone' => 'info', 'href' => '/greencard'],
            ['module' => 'copi', 'key' => 'copi_records', 'label' => 'COPI Records', 'value' => CopiRecord::count(), 'icon' => 'documentText', 'tone' => 'neutral', 'href' => '/copi'],
            ['module' => 'enlookup', 'key' => 'enlookup_schedules', 'label' => 'ENLOOKUP Schedules Open', 'value' => EnlookupSchedule::query()->whereIn('status', [ScheduleStatus::Active, ScheduleStatus::Completed])->count(), 'icon' => 'search', 'tone' => 'info', 'href' => '/enlookup'],
        ];

        return array_values(array_map(
            fn (array $tile) => array_diff_key($tile, ['module' => 0]),
            array_filter($tiles, fn (array $tile) => Modules::allows($role, $tile['module'])),
        ));
    }

    /**
     * The next COMEX dates with how their slots are used, for the bars.
     * Empty when the role cannot open COMEX.
     *
     * @return list<array{id: int, exam_date: string, exam_type: string, total_slots: int, paid: int, pending: int, available: int}>
     */
    public static function upcomingComex(UserRole $role, int $limit = 5): array
    {
        if (! Modules::allows($role, 'comex.schedules')) {
            return [];
        }

        return ComexSchedule::query()
            ->whereDate('exam_date', '>=', today())
            ->withCount(['examinees as paid_count' => fn ($query) => $query->whereNotNull('or_no'), 'examinees as pending_count' => fn ($query) => $query->whereNull('or_no')])
            ->orderBy('exam_date')
            ->limit($limit)
            ->get()
            ->map(fn (ComexSchedule $schedule) => [
                'id' => $schedule->id,
                'exam_date' => $schedule->exam_date->toDateString(),
                'exam_type' => $schedule->exam_type->label(),
                'total_slots' => $schedule->total_slots,
                'paid' => $schedule->paid_count,
                'pending' => $schedule->pending_count,
                'available' => $schedule->availableSlots($schedule->paid_count),
            ])
            ->all();
    }
}
