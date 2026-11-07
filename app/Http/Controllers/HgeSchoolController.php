<?php

namespace App\Http\Controllers;

use App\Http\Requests\HgeSchoolRequest;
use App\Models\AuditLog;
use App\Models\HgeSchool;
use App\Support\Hge\RecycleBin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The schools and campuses that submit Latin Honor lists (HGE, admin only). A
 * school with uploads or graduate records cannot be removed; one without is
 * moved to the recycle bin, so it can be restored.
 */
class HgeSchoolController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Hge/Schools/Index', [
            'schools' => HgeSchool::query()
                ->withCount(['uploads', 'graduates'])
                ->orderBy('school_name')
                ->orderBy('campus')
                ->get()
                ->map(fn (HgeSchool $school) => [
                    'id' => $school->id,
                    'school_name' => $school->school_name,
                    'campus' => $school->campus,
                    'address' => $school->address,
                    'status' => $school->status,
                    'uploads_count' => $school->uploads_count,
                    'graduates_count' => $school->graduates_count,
                ]),
        ]);
    }

    public function store(HgeSchoolRequest $request): RedirectResponse
    {
        $school = HgeSchool::create($request->validated());

        AuditLog::record('hge.school.created', $school, after: $request->validated());

        return back()->with('status', 'School added.');
    }

    public function update(HgeSchoolRequest $request, HgeSchool $school): RedirectResponse
    {
        $before = $school->only('school_name', 'address', 'campus');
        $school->update($request->validated());

        AuditLog::record('hge.school.updated', $school, before: $before, after: $request->validated());

        return back()->with('status', 'School updated.');
    }

    public function status(Request $request, HgeSchool $school): RedirectResponse
    {
        $before = $school->status;
        $status = $before === 'active' ? 'disabled' : 'active';
        $school->update(['status' => $status]);

        AuditLog::record('hge.school.updated', $school, before: ['status' => $before], after: ['status' => $status]);

        return back()->with('status', $status === 'active' ? 'School enabled.' : 'School disabled.');
    }

    public function destroy(Request $request, HgeSchool $school): RedirectResponse
    {
        $uploads = $school->uploads()->count();
        $graduates = $school->graduates()->count();

        if ($uploads > 0 || $graduates > 0) {
            return back()->with('error', "This school cannot be removed: it has {$uploads} upload(s) and {$graduates} graduate record(s).");
        }

        $label = trim($school->school_name.($school->campus !== '' ? '-'.$school->campus : ''), '-');

        DB::transaction(function () use ($school, $request, $label) {
            RecycleBin::archiveItem('school', $school->id, $label, $school->address, ['school' => $school->getAttributes()], $request->user(), 'School removed');
            $school->delete();
        });

        AuditLog::record('hge.school.removed', $school, before: ['school' => $label]);

        return back()->with('status', 'School removed. It is in the recycle bin.');
    }
}
