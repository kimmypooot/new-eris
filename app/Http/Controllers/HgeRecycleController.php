<?php

namespace App\Http\Controllers;

use App\Http\Requests\HgeRemovalRequest;
use App\Models\AuditLog;
use App\Support\Hge\RecycleBinService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Recycle Bin (HGE, admin only): everything removed waits here. Restore puts it
 * back under its original id; "delete permanently" removes it for good and needs
 * a reason, which goes to the audit log.
 */
class HgeRecycleController extends Controller
{
    public function index(Request $request, RecycleBinService $bin): Response
    {
        $filters = [
            'name' => trim((string) $request->query('name', '')),
            'type' => array_key_exists((string) $request->query('type'), RecycleBinService::TYPES) ? $request->query('type') : '',
            'via' => in_array($request->query('via'), RecycleBinService::VIA, true) ? $request->query('via') : '',
        ];

        return Inertia::render('Hge/Recycle/Index', [
            'items' => $bin->list($filters)->withQueryString(),
            'filters' => $filters,
            'types' => collect(RecycleBinService::TYPES)->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])->values(),
        ]);
    }

    public function restore(Request $request, RecycleBinService $bin): RedirectResponse
    {
        $tokens = $this->tokens($request);
        $restored = 0;
        $errors = [];

        foreach ($tokens as $token) {
            $result = $bin->restore($token, $request->user());

            if ($result['ok']) {
                $restored++;
                AuditLog::record('hge.record.restored', after: ['item' => $result['label']]);
            } else {
                $errors[] = $result['error'];
            }
        }

        $response = back();

        if ($restored > 0) {
            $response = $response->with('status', $restored.' item(s) restored.');
        }

        return $errors === [] ? $response : $response->with('error', implode(' ', array_slice(array_unique($errors), 0, 3)));
    }

    public function purge(HgeRemovalRequest $request, RecycleBinService $bin): RedirectResponse
    {
        $purged = [];

        foreach ($this->tokens($request) as $token) {
            if (($label = $bin->purge($token)) !== null) {
                $purged[] = $label;
            }
        }

        if ($purged === []) {
            return back()->with('error', 'Nothing was deleted.');
        }

        AuditLog::record('hge.record.purged', after: ['items' => array_slice($purged, 0, 20), 'count' => count($purged), 'reason' => $request->validated('reason')]);

        return back()->with('status', count($purged).' item(s) deleted permanently.');
    }

    /**
     * @return list<string>
     */
    private function tokens(Request $request): array
    {
        $request->validate(['items' => ['required', 'array', 'min:1', 'max:500'], 'items.*' => ['string', 'regex:/^(record|item):\d+$/']], ['items.required' => 'Select at least one item.']);

        return array_values(array_unique($request->input('items')));
    }
}
