<?php

namespace App\Http\Controllers;

use App\Enums\UserRole;
use App\Support\Hge\HelpGuide;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

/**
 * The HGE help guide, open to every signed-in user. Administrator-only sections
 * are left out for a plain user.
 */
class HgeHelpController extends Controller
{
    public function index(Request $request): Response
    {
        return Inertia::render('Hge/Help/Index', [
            'groups' => HelpGuide::forRole($request->user()->role === UserRole::Admin),
        ]);
    }
}
