<?php

namespace App\Http\Controllers;

use App\Enums\UploadStatus;
use App\Models\AuditLog;
use App\Models\HgeApplication;
use App\Models\HgeDraft;
use App\Models\HgeGraduate;
use App\Models\HgeSchool;
use App\Models\HgeUpload;
use App\Support\Hge\ColumnFilters;
use App\Support\Hge\Extraction\AiKeySlots;
use App\Support\Hge\SchoolRecordsReport;
use App\Support\Hge\UploadMover;
use App\Support\Hge\UploadRemoval;
use App\Support\Hge\UploadSearch;
use App\Support\Hge\UploadSummary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * School Records: which lists exist for which school and year, and where each
 * stands. Open to every HGE user to look at; the actions on an upload
 * (review, read again, remove) are for administrators.
 */
class HgeRecordsController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = $this->filters($request);

        return Inertia::render('Hge/Records/Index', [
            'uploads' => (new UploadSearch($filters))->paginate()->withQueryString(),
            'filters' => [
                'school_id' => $filters['school_id'],
                'school_year' => $filters['school_year'],
                'cf' => $filters['columns'],
                'sort' => $filters['sort'],
                'dir' => $filters['dir'],
            ],
            'schools' => HgeSchool::query()->whereHas('uploads')->orderBy('school_name')->orderBy('campus')->get()
                ->map(fn (HgeSchool $school) => ['value' => $school->id, 'label' => trim($school->school_name.'-'.$school->campus, '-')]),
            'years' => HgeUpload::query()->distinct()->orderByDesc('school_year')->pluck('school_year'),
            'summary' => UploadSearch::summary(),
            'isAdmin' => $request->user()->isAdmin(),
        ]);
    }

    public function columnValues(Request $request): JsonResponse
    {
        $column = (string) $request->query('column');
        abort_unless(in_array($column, UploadSearch::COLUMNS, true), 404);

        return response()->json((new UploadSearch($this->filters($request)))->columnValues($column, (string) $request->query('q', '')));
    }

    public function report(Request $request): BinaryFileResponse
    {
        $path = SchoolRecordsReport::build($request->integer('school_id') ?: null, trim((string) $request->query('school_year', '')) ?: null);

        return response()->download($path, 'SCHOOL_RECORDS_SUMMARY_'.now()->toDateString().'.xlsx')->deleteFileAfterSend();
    }

    public function show(Request $request, HgeUpload $upload, UploadMover $mover): Response
    {
        $upload->load(['school', 'uploader']);
        $isAdmin = $request->user()->isAdmin();
        $saved = HgeGraduate::query()->where('upload_id', $upload->id)->count();
        $applied = HgeApplication::query()->whereIn('graduate_id', HgeGraduate::query()->where('upload_id', $upload->id)->select('id'))->count();

        return Inertia::render('Hge/Records/Show', [
            'upload' => [
                ...UploadSummary::of($upload),
                'uploaded_at' => $upload->created_at?->toDateString(),
                'uploaded_by' => $upload->uploader?->name,
                'updated_at' => $upload->updated_at?->toDateTimeString(),
                'file_size' => $upload->file_size,
                'upload_number' => $upload->upload_number,
                'records' => $upload->records_extracted,
                'saved_count' => $saved,
                'applied_count' => $applied,
                'staged_count' => count(HgeDraft::where('upload_id', $upload->id)->value('rows') ?? []),
                'file_url' => route('hge.uploads.file', $upload),
            ],
            'isAdmin' => $isAdmin,
            'canRemove' => $isAdmin && $upload->records_extracted === 0,
            'canReextract' => $isAdmin && $upload->extraction_status === UploadStatus::Reviewed,
            'hasAi' => AiKeySlots::usable() !== [],
            // Where a list filed under the wrong campus or school can be moved to (administrators only).
            'campuses' => $isAdmin ? $mover->campusesFor($upload) : [],
            'targets' => $isAdmin ? $mover->targetsFor($upload) : [],
        ]);
    }

    /**
     * The original file, the source of truth for what the records say. A PDF or
     * photo shows in the browser; an Excel template downloads.
     */
    public function file(HgeUpload $upload)
    {
        $disk = Storage::disk('hge');
        abort_unless($disk->exists($upload->path), 404, 'The original file is not available.');

        $inline = ! str_ends_with($upload->stored_filename, '.xlsx');
        $type = match (strtolower(pathinfo($upload->stored_filename, PATHINFO_EXTENSION))) {
            'jpg', 'jpeg' => 'image/jpeg',
            'png' => 'image/png',
            'xlsx' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            default => 'application/pdf',
        };

        return response()->file($disk->path($upload->path), [
            'Content-Type' => $type,
            'Content-Disposition' => ($inline ? 'inline' : 'attachment').'; filename="'.addslashes($upload->original_filename).'"',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function destroy(Request $request, HgeUpload $upload, UploadRemoval $removal): RedirectResponse
    {
        abort_unless($request->user()->isAdmin(), 403);

        $result = $removal->remove($upload, $request->user());

        if (! $result['ok']) {
            return back()->with('error', $result['message']);
        }

        AuditLog::record('hge.upload.removed', $upload, before: ['file' => $result['label']]);

        return redirect()->route('hge.records')->with('status', 'Upload removed. It is in the recycle bin.');
    }

    /**
     * @return array{school_id: int|null, school_year: string|null, columns: array<string, list<?string>>, sort: string, dir: string}
     */
    private function filters(Request $request): array
    {
        $sort = (string) $request->query('sort', '');

        return [
            'school_id' => $request->integer('school_id') ?: null,
            'school_year' => trim((string) $request->query('school_year', '')) ?: null,
            'columns' => ColumnFilters::parse($request->query('cf'), UploadSearch::COLUMNS),
            'sort' => in_array($sort, UploadSearch::COLUMNS, true) ? $sort : '',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];
    }
}
