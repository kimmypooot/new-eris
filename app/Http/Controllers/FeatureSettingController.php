<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\Features;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Where an administrator switches a feature (a module such as HGE) on or off.
 */
class FeatureSettingController extends Controller
{
    public function index(Features $features): Response
    {
        return Inertia::render('Settings/Features/Index', ['features' => $features->all()]);
    }

    public function update(Request $request, Features $features, string $feature): RedirectResponse
    {
        abort_unless($features->exists($feature), 404);

        $enabled = $request->validate(['enabled' => ['required', 'boolean']])['enabled'];
        $before = $features->enabled($feature);

        $features->set($feature, $enabled, $request->user());

        AuditLog::record('feature.'.($enabled ? 'enabled' : 'disabled'), before: ['feature' => $feature, 'enabled' => $before], after: ['feature' => $feature, 'enabled' => $enabled]);

        return back()->with('status', $enabled ? 'Feature switched on.' : 'Feature switched off.');
    }
}
