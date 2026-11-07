<?php

namespace App\Http\Controllers;

use App\Jobs\SplitAtonUpload;
use App\Models\AtonUpload;
use App\Models\AuditLog;
use App\Support\Aton\PdfSplitter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use ZipArchive;

/**
 * ATON file management: upload certificate PDFs, follow their splitting, split
 * again, download the splits of one upload as a zip, or delete an upload with
 * everything made from it.
 */
class AtonUploadController extends Controller
{
    public function index(Request $request): Response
    {
        $uploads = AtonUpload::query()
            ->with('uploader:id,name')
            ->latest('id')
            ->paginate(15)
            ->through(fn (AtonUpload $upload) => [
                'id' => $upload->id,
                'original_name' => $upload->original_name,
                'size' => $upload->size,
                'status' => $upload->status,
                'total_pages' => $upload->total_pages,
                'pages_done' => $upload->pages_done,
                'written' => $upload->written,
                'flagged' => $upload->flagged,
                'failed' => $upload->failed,
                'error_message' => $upload->error_message,
                'uploader' => $upload->uploader?->name,
                'created_at' => $upload->created_at->toIso8601String(),
                'finished_at' => $upload->finished_at?->toIso8601String(),
            ]);

        return Inertia::render('Aton/Files', ['uploads' => $uploads]);
    }

    public function store(Request $request): RedirectResponse
    {
        $request->validate([
            'files' => ['required', 'array', 'min:1', 'max:20'],
            'files.*' => ['file', 'mimes:pdf', 'max:51200'],
        ]);

        $count = 0;

        foreach ($request->file('files') as $file) {
            if (! $this->isPdf($file)) {
                return back()->withErrors(['files' => '"'.$file->getClientOriginalName().'" is not a PDF file.']);
            }

            $name = Str::slug(pathinfo($file->getClientOriginalName(), PATHINFO_FILENAME), '_') ?: 'upload';
            $upload = AtonUpload::create([
                'original_name' => $file->getClientOriginalName(),
                'path' => $file->storeAs('aton/files', now()->timestamp.'_'.Str::lower(Str::random(6)).'_'.$name.'.pdf'),
                'size' => $file->getSize(),
                'uploaded_by' => $request->user()->id,
            ]);

            AuditLog::record('aton.uploaded', $upload, after: ['filename' => $upload->original_name]);
            SplitAtonUpload::dispatch($upload);
            $count++;
        }

        return back()->with('status', $count === 1 ? 'The file is queued for splitting.' : "{$count} files are queued for splitting.");
    }

    public function resplit(Request $request, AtonUpload $upload, PdfSplitter $splitter): RedirectResponse
    {
        if ($upload->isWorking()) {
            return back()->withErrors(['upload' => 'This file is still being split.']);
        }

        if (! Storage::exists($upload->path)) {
            return back()->withErrors(['upload' => 'The original file is no longer stored.']);
        }

        $splitter->reset($upload);
        AuditLog::record('aton.resplit', $upload, after: ['filename' => $upload->original_name]);
        SplitAtonUpload::dispatch($upload);

        return back()->with('status', 'The file is queued to be split again. Signatories and print marks are kept.');
    }

    public function download(Request $request, AtonUpload $upload): BinaryFileResponse|RedirectResponse
    {
        $splits = $upload->splits()->get();

        if ($splits->isEmpty()) {
            return back()->withErrors(['upload' => 'This upload has no splits to download.']);
        }

        $path = tempnam(sys_get_temp_dir(), 'aton_zip_');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($splits as $split) {
            if (Storage::exists($split->path)) {
                $zip->addFile(Storage::path($split->path), $split->filename);
            }
        }

        $zip->close();
        AuditLog::record('aton.batch_downloaded', $upload, after: ['filename' => $upload->original_name, 'files' => $splits->count()]);

        return response()->download($path, Str::slug(pathinfo($upload->original_name, PATHINFO_FILENAME), '_').'_splits.zip')->deleteFileAfterSend();
    }

    public function original(Request $request, AtonUpload $upload): BinaryFileResponse
    {
        abort_unless(Storage::exists($upload->path), 404);
        AuditLog::record('aton.upload_viewed', $upload, after: ['filename' => $upload->original_name]);

        return response()->file(Storage::path($upload->path), ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.addslashes($upload->original_name).'"']);
    }

    public function destroy(Request $request, AtonUpload $upload): RedirectResponse
    {
        if ($upload->isWorking()) {
            return back()->withErrors(['upload' => 'This file is still being split.']);
        }

        foreach ($upload->splits()->pluck('path') as $path) {
            Storage::delete($path);
        }

        Storage::delete($upload->path);
        AuditLog::record('aton.upload_deleted', $upload, before: ['filename' => $upload->original_name, 'splits' => $upload->splits()->count()]);
        $upload->delete();

        return back()->with('status', 'The upload and its splits were deleted.');
    }

    /**
     * A PDF by what the file holds, not only by what it is called.
     */
    private function isPdf(UploadedFile $file): bool
    {
        return str_starts_with((string) @file_get_contents($file->getRealPath(), false, null, 0, 5), '%PDF-');
    }
}
