<?php

namespace App\Http\Controllers;

use App\Enums\GraduateSource;
use App\Enums\LatinHonor;
use App\Http\Requests\HgeGraduateRequest;
use App\Http\Requests\HgeRemovalRequest;
use App\Models\AuditLog;
use App\Models\HgeGraduate;
use App\Models\HgeSchool;
use App\Support\Hge\ApplicationService;
use App\Support\Hge\DuplicateFinder;
use App\Support\Hge\GraduateRemoval;
use App\Support\Hge\GraduateSearch;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Honor Grad Look-Up: does this person hold a Latin Honor? Open to every HGE
 * user; correcting or removing a saved record is for administrators only.
 */
class HgeLookupController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $this->filters($request);
        $records = (new GraduateSearch($filters))->paginate()->withQueryString();

        // Looking a person up is auditable; paging through the same results is not.
        if ($records->currentPage() === 1 && collect($filters)->except(['sort', 'dir'])->filter()->isNotEmpty()) {
            AuditLog::record('hge.search', after: array_filter($filters));
        }

        return Inertia::render('Hge/Lookup/Index', [
            'records' => $records,
            'filters' => [
                'search' => $filters['name'],
                'school_id' => $filters['school_id'],
                'year' => $filters['year'],
                'status' => $filters['status'],
                'cf' => $filters['columns'],
                'sort' => $filters['sort'],
                'dir' => $filters['dir'],
            ],
            'schools' => HgeSchool::query()->whereHas('uploads')->orderBy('school_name')->orderBy('campus')->get()
                ->map(fn (HgeSchool $school) => ['value' => $school->id, 'label' => trim($school->school_name.'-'.$school->campus, '-')]),
            'years' => HgeGraduate::query()->distinct()->orderByDesc('graduation_year')->pluck('graduation_year'),
            'honors' => collect(LatinHonor::cases())->map(fn (LatinHonor $honor) => ['value' => $honor->value, 'label' => $honor->label()]),
            'canEdit' => $request->user()->isAdmin(),
        ]);
    }

    /**
     * The values a column's filter box offers, given the other filters.
     */
    public function columnValues(Request $request): JsonResponse
    {
        $column = (string) $request->query('column');
        abort_unless(in_array($column, GraduateSearch::COLUMNS, true), 404);

        return response()->json((new GraduateSearch($this->filters($request)))->columnValues($column, (string) $request->query('q', '')));
    }

    /**
     * The graduation years a school has records for, for the bulk date dialog.
     */
    public function schoolYears(Request $request): JsonResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        return response()->json(['years' => HgeGraduate::query()->where('school_id', $request->integer('school_id'))->distinct()->orderByDesc('graduation_year')->pluck('graduation_year')]);
    }

    /**
     * Fills in the date of graduation of every record of one school and year at once:
     * the workaround for lists whose PDF never had a date column. The date must be in
     * the year chosen, so a record's year keeps agreeing with its date.
     */
    public function bulkDate(Request $request): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $data = $request->validate([
            'school_id' => ['required', 'integer', 'exists:hge_schools,id'],
            'year' => ['required', 'integer', 'between:1901,2155'],
            'graduation_date' => ['required', 'date_format:Y-m-d'],
        ], ['school_id.*' => 'Select a school.', 'year.*' => 'Select a year.', 'graduation_date.*' => 'Select a valid date of graduation.']);

        if ((int) substr($data['graduation_date'], 0, 4) !== (int) $data['year']) {
            return back()->with('error', "The date must be in {$data['year']}, the year you selected. To move records to another year, edit them individually.");
        }

        $updated = HgeGraduate::query()->where('school_id', $data['school_id'])->where('graduation_year', $data['year'])->update(['graduation_date' => $data['graduation_date']]);

        if ($updated === 0) {
            return back()->with('error', 'No honor graduate records were found for this school and year.');
        }

        AuditLog::record('hge.record.updated', after: ['bulk_graduation_date' => $data['graduation_date'], 'school_id' => $data['school_id'], 'year' => $data['year'], 'updated' => $updated]);

        return back()->with('status', "{$updated} record(s) updated.");
    }

    /**
     * The original record and every duplicate confirmed against it, for the details dialog.
     */
    public function duplicates(HgeGraduate $graduate, DuplicateFinder $duplicates): JsonResponse
    {
        $details = $duplicates->details($graduate->id);

        abort_if($details === null, 404);

        return response()->json($details);
    }

    public function update(HgeGraduateRequest $request, HgeGraduate $graduate): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $before = $graduate->only('graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year');

        // Correcting a saved record by hand means it is no longer plain AI/OCR output.
        $graduate->update([
            'graduate_name' => $request->validated('graduate_name'),
            'course' => $request->validated('course'),
            'latin_honor' => $request->validated('latin_honor'),
            'graduation_date' => $request->validated('graduation_date'),
            'graduation_year' => $request->year(),
            'source' => GraduateSource::Manual,
        ]);

        AuditLog::record('hge.record.updated', $graduate, before: $before, after: $graduate->only('graduate_name', 'course', 'latin_honor', 'graduation_date', 'graduation_year'));

        return back()->with('status', 'Record updated.');
    }

    public function destroy(HgeRemovalRequest $request, HgeGraduate $graduate, GraduateRemoval $removal): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $result = $removal->remove($graduate, $request->user(), $request->validated('reason'));

        if (! $result['ok']) {
            return back()->with('error', $result['error']);
        }

        AuditLog::record('hge.record.removed', $graduate, before: ['graduate_name' => $graduate->graduate_name], after: ['reason' => $request->validated('reason')]);

        return back()->with('status', 'Record removed. It is in the recycle bin.');
    }

    /**
     * Records that the graduate's Latin Honor was filed as an HGE application.
     * Open to every HGE user.
     */
    public function file(Request $request, HgeGraduate $graduate, ApplicationService $applications): RedirectResponse
    {
        $date = $request->validate(['application_date' => ['required', 'date_format:Y-m-d']], ['application_date.*' => 'Select a valid date of application.'])['application_date'];
        $result = $applications->file($graduate, $date, $request->user());

        if (! $result['ok']) {
            return back()->with('error', $result['error']);
        }

        AuditLog::record('hge.application.filed', $graduate, after: ['graduate_name' => $graduate->graduate_name, 'date' => $date]);

        return back()->with('status', 'Application recorded.');
    }

    public function approve(Request $request, HgeGraduate $graduate, ApplicationService $applications): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $date = $request->validate(['approval_date' => ['required', 'date_format:Y-m-d']], ['approval_date.*' => 'Select a valid date of approval.'])['approval_date'];
        $result = $applications->approve($graduate, $date, $request->user());

        if (! $result['ok']) {
            return back()->with('error', $result['error']);
        }

        AuditLog::record('hge.application.approved', $graduate, after: ['graduate_name' => $graduate->graduate_name, 'date' => $date]);

        return back()->with('status', 'Application approved.');
    }

    /**
     * Undoes the latest step: a filing (anyone) or an approval (administrator).
     */
    public function revert(Request $request, HgeGraduate $graduate, ApplicationService $applications): RedirectResponse
    {
        $result = $applications->revert($graduate, $request->user()->isAdmin());

        if (! $result['ok']) {
            return back()->with('error', $result['error']);
        }

        AuditLog::record('hge.application.reverted', $graduate, after: ['graduate_name' => $graduate->graduate_name, 'reverted' => $result['reverted']]);

        return back()->with('status', $result['reverted'] === 'approval' ? 'Approval reverted. The application is back to processing.' : 'Application reverted.');
    }

    /**
     * The Look-Up filters from the query string.
     *
     * @return array{school_id: int|null, year: int|null, name: string, status: string, applied_year: int|null, columns: array<string, list<?string>>, sort: string, dir: string}
     */
    private function filters(Request $request): array
    {
        $sort = (string) $request->query('sort', '');

        return [
            'school_id' => $request->integer('school_id') ?: null,
            'year' => $request->integer('year') ?: null,
            'name' => trim((string) $request->query('search', '')),
            'status' => in_array($request->query('status'), ['pending', 'approved'], true) ? $request->query('status') : '',
            'applied_year' => $request->integer('applied_year') ?: null,
            'columns' => GraduateSearch::parseColumnFilters($request->query('cf')),
            'sort' => in_array($sort, GraduateSearch::COLUMNS, true) ? $sort : '',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];
    }
}
