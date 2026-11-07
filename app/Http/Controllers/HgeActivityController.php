<?php

namespace App\Http\Controllers;

use App\Support\Hge\ActivityLogSearch;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Activity Log (HGE, admin only): the module's slice of the audit log.
 */
class HgeActivityController extends Controller
{
    public function index(Request $request): Response
    {
        $filters = [
            'user_id' => $request->integer('user_id') ?: null,
            'action' => trim((string) $request->query('action', '')) ?: null,
            'date_from' => $this->date($request->query('date_from')),
            'date_to' => $this->date($request->query('date_to')),
        ];
        $log = new ActivityLogSearch($filters);

        return Inertia::render('Hge/Activity/Index', [
            'entries' => $log->paginate()->withQueryString(),
            'filters' => $filters,
            'actions' => $log->actions(),
            'users' => $log->users(),
        ]);
    }

    private function date(mixed $value): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1 ? $value : null;
    }
}
