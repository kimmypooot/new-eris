<?php

namespace App\Http\Controllers;

use App\Http\Requests\HgeRemovalRequest;
use App\Models\AuditLog;
use App\Models\HgeGraduate;
use App\Models\HgeSchool;
use App\Support\Hge\DuplicateFinder;
use App\Support\Hge\GraduateRemoval;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Duplicate Records (HGE, admin only): saved records with the same name at any
 * school and year. The copy with a filed application prevails; the extra copies
 * can be removed (to the recycle bin), but at least one always stays.
 */
class HgeDuplicatesController extends Controller
{
    private const GROUP_LIMIT = 100;

    public function index(Request $request, DuplicateFinder $duplicates): Response
    {
        $groups = $duplicates->savedGroups($request->integer('school_id') ?: null, $request->integer('year') ?: null);

        return Inertia::render('Hge/Duplicates/Index', [
            'groups' => array_slice($groups, 0, self::GROUP_LIMIT),
            'totalGroups' => count($groups),
            'extraCopies' => array_sum(array_map(fn (array $group) => count($group['members']) - 1, $groups)),
            'filters' => ['school_id' => $request->integer('school_id') ?: null, 'year' => $request->integer('year') ?: null],
            'schools' => HgeSchool::query()->where('status', 'active')->orderBy('school_name')->orderBy('campus')->get()
                ->map(fn (HgeSchool $school) => ['value' => $school->id, 'label' => trim($school->school_name.'-'.$school->campus, '-')]),
            'years' => HgeGraduate::query()->distinct()->orderByDesc('graduation_year')->pluck('graduation_year'),
        ]);
    }

    public function destroy(HgeRemovalRequest $request, DuplicateFinder $duplicates, GraduateRemoval $removal): RedirectResponse
    {
        $ids = $request->validate(['ids' => ['required', 'array', 'min:1'], 'ids.*' => ['integer']], ['ids.required' => 'Select at least one duplicate record to remove.'])['ids'];
        $result = $duplicates->removeCopies($ids, $request->user(), $request->validated('reason'), $removal);

        if ($result['removed'] === 0) {
            return back()->with('error', $result['skipped'][0] ?? 'Nothing was removed.');
        }

        AuditLog::record('hge.duplicates.removed', after: ['removed' => $result['removed'], 'reason' => $request->validated('reason')]);

        return back()->with('status', $result['removed'].' duplicate record(s) moved to the recycle bin.'.($result['skipped'] ? ' '.count($result['skipped']).' skipped.' : ''));
    }
}
