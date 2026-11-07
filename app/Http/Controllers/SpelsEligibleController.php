<?php

namespace App\Http\Controllers;

use App\Enums\Eligibility;
use App\Http\Requests\ImportSpelsRequest;
use App\Models\AuditLog;
use App\Models\SpelsEligible;
use App\Support\Spels\EligibleImporter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The SPELS central database: the list of eligibles of each eligibility, and
 * the CSV import and delete-all that maintain it.
 */
class SpelsEligibleController extends Controller
{
    private const SORTS = ['certno', 'issue_date', 'eff_date', 'lname', 'fname', 'birth_date'];

    public function index(Request $request): Response
    {
        $eligibility = Eligibility::tryFrom((string) $request->query('eligibility'));
        $filters = [
            'eligibility' => $eligibility?->value ?? '',
            'search' => trim((string) $request->query('search', '')),
            'sort' => in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : 'lname',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        // Personal data: record who opened an eligibility's list (not each search, sort or page).
        if ($eligibility !== null && ! $request->hasAny(['page', 'search', 'sort'])) {
            AuditLog::record('spels.eligibles.viewed', after: ['eligibility' => $eligibility->value]);
        }

        $eligibles = $eligibility === null ? null : SpelsEligible::query()
            ->where('eligibility', $eligibility)
            ->when($filters['search'] !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('certno', 'like', '%'.$filters['search'].'%')
                ->orWhere('lname', 'like', '%'.$filters['search'].'%')
                ->orWhere('fname', 'like', '%'.$filters['search'].'%')
                ->orWhere('mname', 'like', '%'.$filters['search'].'%')))
            ->orderBy($filters['sort'], $filters['dir'])
            ->orderBy('id')
            ->paginate(50)
            ->withQueryString()
            ->through(fn (SpelsEligible $eligible) => [
                'id' => $eligible->id,
                'certno' => $eligible->certno,
                'issue_date' => $eligible->issue_date?->toDateString(),
                'eff_date' => $eligible->eff_date?->toDateString(),
                'lname' => $eligible->lname,
                'fname' => $eligible->fname,
                'mname' => $eligible->mname,
                'extname' => $eligible->extname,
                'birth_date' => $eligible->birth_date?->toDateString(),
                'birth_place' => $eligible->birth_place,
            ]);

        return Inertia::render('Spels/Index', [
            'eligibilities' => $this->eligibilities(),
            'filters' => $filters,
            'eligibles' => $eligibles,
        ]);
    }

    public function importPage(Request $request): Response
    {
        $counts = SpelsEligible::query()->selectRaw('eligibility, COUNT(*) as total')->groupBy('eligibility')->pluck('total', 'eligibility');

        return Inertia::render('Spels/Import', [
            'eligibilities' => array_map(fn (array $row) => [...$row, 'count' => (int) ($counts[$row['value']] ?? 0)], $this->eligibilities()),
            'canDelete' => Gate::allows('purge-spels'),
        ]);
    }

    public function import(ImportSpelsRequest $request, string $eligibility, EligibleImporter $importer): RedirectResponse
    {
        $eligibility = Eligibility::tryFrom($eligibility) ?? abort(404);
        $result = $importer->import($eligibility, $request->file('csv_file'));

        AuditLog::record('spels.eligibles.imported', after: ['eligibility' => $eligibility->value, 'file' => $request->file('csv_file')->getClientOriginalName(), ...$result->toArray(), 'errors' => count($result->errors)]);

        return back()
            ->with('status', "Import complete. {$result->imported} record(s) processed.")
            ->with('import', $result->toArray());
    }

    /**
     * Deletes every eligible of one eligibility, as the legacy "delete" did.
     */
    public function destroyAll(string $eligibility): RedirectResponse
    {
        Gate::authorize('purge-spels');
        $eligibility = Eligibility::tryFrom($eligibility) ?? abort(404);

        $deleted = SpelsEligible::query()->where('eligibility', $eligibility)->delete();
        AuditLog::record('spels.eligibles.deleted_all', after: ['eligibility' => $eligibility->value, 'deleted' => $deleted]);

        return back()->with('status', "Deleted {$deleted} record(s) of {$eligibility->label()}.");
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    private function eligibilities(): array
    {
        return array_map(fn (Eligibility $eligibility) => ['value' => $eligibility->value, 'label' => $eligibility->label()], Eligibility::cases());
    }
}
