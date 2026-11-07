<?php

namespace App\Http\Controllers;

use App\Models\AtonSplit;
use App\Models\AuditLog;
use App\Support\Aton\PageInfo;
use App\Support\Aton\PdfSplitter;
use App\Support\Aton\SignatureStamper;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * The work on one certificate: view it, rename it, sign it, mark it printed.
 * The stored PDF is never altered by signing; the signed copy is made when it
 * is asked for.
 */
class AtonSplitController extends Controller
{
    public function file(Request $request, AtonSplit $split): BinaryFileResponse
    {
        abort_unless(Storage::exists($split->path), 404);
        AuditLog::record('aton.viewed', $split, after: ['filename' => $split->filename]);

        return response()->file(Storage::path($split->path), ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="'.$split->filename.'"']);
    }

    /**
     * The certificate with its signatory stamped on it.
     */
    public function signed(Request $request, AtonSplit $split): Response
    {
        abort_unless($split->isSigned() && Storage::exists($split->path), 404);
        AuditLog::record('aton.viewed_signed', $split, after: ['filename' => $split->filename]);

        return response(SignatureStamper::stamp(Storage::path($split->path), $split->signatory_name, $split->signatory_title), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="signed_'.$split->filename.'"',
            'Cache-Control' => 'private, max-age=0, must-revalidate',
        ]);
    }

    public function rename(Request $request, AtonSplit $split): RedirectResponse
    {
        $data = $request->validate([
            'cseppt' => ['required', 'string', 'max:32'],
            'name' => ['required', 'string', 'max:200'],
            'exam_no' => ['required', 'string', 'max:32'],
        ]);

        $info = [
            'cseppt' => PageInfo::sanitize($data['cseppt']),
            'name' => PageInfo::sanitize($data['name']),
            'exam_no' => PageInfo::sanitize($data['exam_no']),
        ];

        if (in_array('', $info, true)) {
            return back()->withErrors(['name' => 'Use letters and numbers in each part.']);
        }

        $resolved = PdfSplitter::uniqueFilename($info['cseppt'].'_'.$info['name'].'_'.$info['exam_no'], $split->id);

        if ($resolved === null) {
            return back()->withErrors(['name' => 'Too many certificates already have this name.']);
        }

        $incomplete = PageInfo::incomplete($info);
        $path = 'aton/splits/'.$resolved['filename'];

        if ($resolved['filename'] !== $split->filename) {
            abort_unless(Storage::exists($split->path), 404);
            Storage::move($split->path, $path);
        }

        $before = ['filename' => $split->filename];
        $split->update([
            ...$info,
            'filename' => $resolved['filename'],
            'path' => $path,
            'needs_review' => $incomplete || $resolved['deduped'],
            'review_reason' => $incomplete ? AtonSplit::EXTRACTION_FAILED : ($resolved['deduped'] ? AtonSplit::DUPLICATE_KEY : null),
        ]);

        AuditLog::record('aton.renamed', $split, before: $before, after: ['filename' => $split->filename]);

        return back()->with('status', $resolved['deduped'] ? 'Renamed, with a number added because the name was taken.' : 'Renamed.');
    }

    public function sign(Request $request, AtonSplit $split): RedirectResponse
    {
        $data = $request->validate([
            'signatory_name' => ['required', 'string', 'max:200'],
            'signatory_title' => ['required', 'string', 'max:200'],
        ]);

        $split->update([
            'signatory_name' => mb_strtoupper(trim($data['signatory_name'])),
            'signatory_title' => trim($data['signatory_title']),
        ]);

        AuditLog::record('aton.signed', $split, after: ['filename' => $split->filename, 'signatory' => $split->signatory_name]);

        return back()->with('status', 'Signatory saved.');
    }

    public function unsign(Request $request, AtonSplit $split): RedirectResponse
    {
        $before = $split->signatory_name;
        $split->update(['signatory_name' => null, 'signatory_title' => null]);

        AuditLog::record('aton.unsigned', $split, before: ['filename' => $split->filename, 'signatory' => $before]);

        return back()->with('status', 'Signatory removed.');
    }

    public function printed(Request $request, AtonSplit $split): RedirectResponse
    {
        $split->update(['printed_at' => now()]);

        AuditLog::record('aton.printed', $split, after: ['filename' => $split->filename]);

        return back();
    }
}
