<?php

namespace App\Http\Controllers;

use App\Models\AtonSignatory;
use App\Models\AtonSplit;
use App\Models\AtonUpload;
use App\Models\AuditLog;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;

/**
 * ATON home and activity: search the certificates split so far, with the
 * numbers on top, and read what staff did to them. Uploading is in
 * AtonUploadController, the work on one certificate in AtonSplitController.
 */
class AtonController extends Controller
{
    private const SORTS = ['created_at', 'name', 'cseppt', 'exam_no', 'filename'];

    private const STATUSES = ['all', 'needs_review', 'printed', 'signed'];

    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));
        $status = in_array($request->query('status'), self::STATUSES, true) ? $request->query('status') : 'all';
        $sort = in_array($request->query('sort'), self::SORTS, true) ? $request->query('sort') : 'created_at';
        $direction = $request->query('direction') === 'asc' ? 'asc' : 'desc';

        $splits = AtonSplit::query()
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', '%'.str_replace(' ', '_', $search).'%')
                ->orWhere('name', 'like', '%'.$search.'%')
                ->orWhere('exam_no', 'like', '%'.$search.'%')
                ->orWhere('cseppt', 'like', '%'.$search.'%')
                ->orWhere('filename', 'like', '%'.$search.'%')))
            ->when($status === 'needs_review', fn ($query) => $query->where('needs_review', true))
            ->when($status === 'printed', fn ($query) => $query->whereNotNull('printed_at'))
            ->when($status === 'signed', fn ($query) => $query->whereNotNull('signatory_name'))
            ->orderBy($sort, $direction)
            ->orderBy('id', 'desc')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (AtonSplit $split) => [
                'id' => $split->id,
                'filename' => $split->filename,
                'cseppt' => $split->cseppt,
                'name' => $split->name,
                'exam_no' => $split->exam_no,
                'signatory' => $split->isSigned() ? $split->signatory_name.' - '.$split->signatory_title : null,
                'signatory_name' => $split->signatory_name,
                'signatory_title' => $split->signatory_title,
                'printed_at' => $split->printed_at?->toIso8601String(),
                'needs_review' => $split->needs_review,
                'review_reason' => $split->review_reason,
                'created_at' => $split->created_at->toIso8601String(),
            ]);

        return Inertia::render('Aton/Home', [
            'splits' => $splits,
            'filters' => ['search' => $search, 'status' => $status, 'sort' => $sort, 'direction' => $direction],
            'stats' => $this->stats(),
            'signatories' => AtonSignatory::orderBy('name')->get(['id', 'name', 'title']),
        ]);
    }

    public function activity(): Response
    {
        $log = AuditLog::query()
            ->with('user:id,name')
            ->where('action', 'like', 'aton.%')
            ->latest('id')
            ->paginate(50)
            ->through(fn (AuditLog $entry) => [
                'id' => $entry->id,
                'action' => substr($entry->action, strlen('aton.')),
                'user' => $entry->user?->name,
                'detail' => $entry->after['filename'] ?? $entry->before['filename'] ?? $entry->after['upload'] ?? null,
                'created_at' => $entry->created_at->toIso8601String(),
            ]);

        return Inertia::render('Aton/Activity', ['log' => $log]);
    }

    /**
     * @return array{uploads: int, splits: int, uploads_today: int, success_rate: float|null, last_upload_at: string|null, storage_bytes: int}
     */
    private function stats(): array
    {
        $written = (int) AtonUpload::sum('written');
        $failed = (int) AtonUpload::sum('failed');

        return [
            'uploads' => AtonUpload::count(),
            'splits' => AtonSplit::count(),
            'uploads_today' => AtonUpload::whereDate('created_at', today())->count(),
            'success_rate' => $written + $failed > 0 ? round($written / ($written + $failed) * 100, 1) : null,
            'last_upload_at' => AtonUpload::latest('id')->first()?->created_at->toIso8601String(),
            'storage_bytes' => (int) AtonUpload::sum('size') + collect(AtonSplit::pluck('path'))->sum(fn (string $path) => Storage::exists($path) ? Storage::size($path) : 0),
        ];
    }
}
