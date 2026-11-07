<?php

namespace App\Http\Controllers;

use App\Support\DashboardMetrics;
use App\Support\Modules;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The staff landing page, laid out like the IMIS dashboards: a welcome banner
 * with shortcuts, the key figures, upcoming COMEX slots, and the modules the
 * role can open.
 */
class DashboardController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $role = $request->user()->role;

        return Inertia::render('Dashboard', [
            'generatedAt' => now()->toIso8601String(),
            'quickActions' => DashboardMetrics::quickActions($role),
            'metrics' => DashboardMetrics::tiles($role),
            'comex' => DashboardMetrics::upcomingComex($role),
            'sections' => Modules::sections($role),
            'backupHref' => Modules::allows($role, 'spels.backup') ? '/spels-database/backup' : null,
        ]);
    }
}
