<?php

namespace App\Http\Controllers;

use App\Support\Modules;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * A module page that is not ported yet: says what it was in the legacy ERIS
 * and which files it comes from. The page key comes from the route.
 */
class ModuleController extends Controller
{
    public function __invoke(Request $request, string $module): Response
    {
        $page = Modules::pages()[$module];

        return Inertia::render('Modules/Show', [
            'module' => [
                'label' => $page['label'],
                'description' => $page['description'],
                'legacy' => $page['legacy'],
            ],
        ]);
    }
}
