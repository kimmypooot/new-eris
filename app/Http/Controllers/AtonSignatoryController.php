<?php

namespace App\Http\Controllers;

use App\Models\AtonSignatory;
use App\Models\AuditLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The saved signatories offered when signing a certificate.
 */
class AtonSignatoryController extends Controller
{
    public function store(Request $request): RedirectResponse
    {
        $signatory = AtonSignatory::create($this->validated($request));

        AuditLog::record('aton.signatory_added', $signatory, after: ['filename' => $signatory->name]);

        return back()->with('status', 'Signatory saved.');
    }

    public function update(Request $request, AtonSignatory $signatory): RedirectResponse
    {
        $signatory->update($this->validated($request));

        AuditLog::record('aton.signatory_updated', $signatory, after: ['filename' => $signatory->name]);

        return back()->with('status', 'Signatory updated.');
    }

    public function destroy(Request $request, AtonSignatory $signatory): RedirectResponse
    {
        AuditLog::record('aton.signatory_deleted', $signatory, before: ['filename' => $signatory->name]);
        $signatory->delete();

        return back()->with('status', 'Signatory deleted.');
    }

    /**
     * @return array{name: string, title: string}
     */
    private function validated(Request $request): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'title' => ['required', 'string', 'max:200'],
        ]);

        return ['name' => mb_strtoupper(trim($data['name'])), 'title' => trim($data['title'])];
    }
}
