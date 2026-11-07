<?php

namespace App\Http\Controllers;

use App\Http\Requests\HgeKeywordRequest;
use App\Models\AuditLog;
use App\Models\HgeOcrKeyword;
use App\Support\Hge\RecycleBin;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;

/**
 * Course abbreviations an administrator adds for the text and OCR readers,
 * instead of a code change when a row silently disappears from a list.
 */
class HgeOcrKeywordController extends Controller
{
    public function index(): Response
    {
        return Inertia::render('Hge/Keywords/Index', [
            'keywords' => HgeOcrKeyword::query()->orderBy('keyword')->get(['id', 'keyword', 'created_at'])
                ->map(fn (HgeOcrKeyword $keyword) => ['id' => $keyword->id, 'keyword' => $keyword->keyword, 'created_at' => $keyword->created_at?->toDateString()]),
        ]);
    }

    public function store(HgeKeywordRequest $request): RedirectResponse
    {
        $keyword = HgeOcrKeyword::create([...$request->validated(), 'created_by' => $request->user()->id]);

        AuditLog::record('hge.keyword.created', $keyword, after: $request->validated());

        return back()->with('status', 'Course keyword added.');
    }

    public function destroy(Request $request, HgeOcrKeyword $keyword): RedirectResponse
    {
        DB::transaction(function () use ($keyword, $request) {
            RecycleBin::archiveItem('ocr_keyword', $keyword->id, $keyword->keyword, 'OCR course/degree keyword', ['keyword' => $keyword->getAttributes()], $request->user(), 'Keyword removed');
            $keyword->delete();
        });

        AuditLog::record('hge.keyword.removed', $keyword, before: ['keyword' => $keyword->keyword]);

        return back()->with('status', 'Course keyword removed. It is in the recycle bin.');
    }
}
