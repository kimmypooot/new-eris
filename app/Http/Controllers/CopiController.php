<?php

namespace App\Http\Controllers;

use App\Http\Requests\CopiRequest;
use App\Models\AuditLog;
use App\Models\CopiRecord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Correction of Personal Information: resolutions that correct an examinee's
 * record, each with its resolution file. Files are private (the local disk)
 * and served through `file()`, not by a public URL as in the legacy app.
 */
class CopiController extends Controller
{
    public function index(Request $request): Response
    {
        $search = trim((string) $request->query('search', ''));

        $records = CopiRecord::query()
            ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                ->where('name', 'like', '%'.$search.'%')
                ->orWhere('docket_no', 'like', '%'.$search.'%')
                ->orWhere('reso_no', 'like', '%'.$search.'%')
                ->orWhere('error', 'like', '%'.$search.'%')
                ->orWhere('correction', 'like', '%'.$search.'%')))
            ->latest('id')
            ->paginate(25)
            ->withQueryString()
            ->through(fn (CopiRecord $record) => [
                'id' => $record->id,
                'name' => $record->name,
                'subjects' => $record->subjects,
                'docket_no' => $record->docket_no,
                'reso_no' => $record->reso_no,
                'date_reso' => $record->date_reso->toDateString(),
                'decision' => $record->decision,
                'error' => $record->error,
                'correction' => $record->correction,
                'remarks' => $record->remarks,
                'has_file' => $record->file_path !== null,
            ]);

        return Inertia::render('Copi/Index', [
            'records' => $records,
            'search' => $search,
            'subjects' => CopiRecord::SUBJECTS,
        ]);
    }

    public function store(CopiRequest $request): RedirectResponse
    {
        $record = CopiRecord::create([
            ...$request->safe()->except('resolution_file'),
            'file_path' => $this->storeFile($request->file('resolution_file'), $request->validated()),
            'created_by' => $request->user()->id,
        ]);

        AuditLog::record('copi.created', $record, after: $request->safe()->except('resolution_file'));

        return back()->with('status', 'COPI record added.');
    }

    public function update(CopiRequest $request, CopiRecord $record): RedirectResponse
    {
        $before = $record->only('name', 'subjects', 'docket_no', 'reso_no', 'date_reso', 'decision', 'error', 'correction', 'remarks');
        $path = $record->file_path;

        if ($request->hasFile('resolution_file')) {
            $path = $this->storeFile($request->file('resolution_file'), $request->validated());

            if ($record->file_path !== null && $record->file_path !== $path) {
                Storage::delete($record->file_path);
            }
        }

        $record->update([...$request->safe()->except('resolution_file'), 'file_path' => $path]);
        AuditLog::record('copi.updated', $record, before: $before, after: $request->safe()->except('resolution_file'));

        return back()->with('status', 'COPI record updated.');
    }

    public function destroy(CopiRecord $record): RedirectResponse
    {
        if ($record->file_path !== null) {
            Storage::delete($record->file_path);
        }

        $record->delete();
        AuditLog::record('copi.deleted', $record, before: ['name' => $record->name, 'reso_no' => $record->reso_no]);

        return back()->with('status', 'COPI record deleted.');
    }

    public function file(CopiRecord $record): StreamedResponse
    {
        abort_unless($record->file_path !== null && Storage::exists($record->file_path), 404);

        AuditLog::record('copi.file.downloaded', $record);

        return Storage::download($record->file_path);
    }

    /**
     * Keeps the file at copi/{resolution date}/{resolution no}/{name} - {docket}.{ext},
     * the legacy layout. A second file with the same name gets a random suffix.
     *
     * @param  array<string, mixed>  $data
     */
    private function storeFile(UploadedFile $file, array $data): string
    {
        $directory = 'copi/'.$data['date_reso'].'/'.preg_replace('/[^a-zA-Z0-9-_]/', '_', $data['reso_no']);
        $name = trim(preg_replace('/[^a-zA-Z0-9-_ ]/', '', $data['name'])).' - '.preg_replace('/[^a-zA-Z0-9-_]/', '', $data['docket_no']);
        $extension = strtolower($file->getClientOriginalExtension());

        $filename = "{$name}.{$extension}";
        if (Storage::exists("{$directory}/{$filename}")) {
            $filename = $name.'-'.substr(bin2hex(random_bytes(3)), 0, 6).".{$extension}";
        }

        return $file->storeAs($directory, $filename);
    }
}
