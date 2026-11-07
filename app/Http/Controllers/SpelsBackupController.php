<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\Spels\Backups;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Backups of the SPELS central database. Unlike the legacy page there is no
 * "send by email": a backup is personal data and is downloaded from here.
 */
class SpelsBackupController extends Controller
{
    public function index(Backups $backups): Response
    {
        return Inertia::render('Spels/Backups', ['backups' => $backups->all()]);
    }

    public function store(Backups $backups): RedirectResponse
    {
        $name = $backups->create();
        AuditLog::record('spels.backup.created', after: ['file' => $name]);

        return back()->with('status', "Backup {$name} created.");
    }

    public function download(Backups $backups, string $name): StreamedResponse
    {
        $path = $backups->path($name) ?? abort(404);
        AuditLog::record('spels.backup.downloaded', after: ['file' => $name]);

        return Storage::download($path);
    }

    public function destroy(Backups $backups, string $name): RedirectResponse
    {
        Storage::delete($backups->path($name) ?? abort(404));
        AuditLog::record('spels.backup.deleted', after: ['file' => $name]);

        return back()->with('status', 'Backup deleted.');
    }
}
