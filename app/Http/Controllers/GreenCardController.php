<?php

namespace App\Http\Controllers;

use App\Models\AuditLog;
use App\Support\GreenCards\GreenCards;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Storage;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Database of Green Card: a searchable list of the scanned cards and a
 * viewer. Read-only, as in the legacy app. Opening a card is logged, since a
 * card is one person's record (RA 10173).
 */
class GreenCardController extends Controller
{
    private const PER_PAGE = 25;

    public function index(Request $request, GreenCards $cards): Response
    {
        $filters = [
            'search' => trim((string) $request->query('search', '')),
            'sort' => $request->query('sort') === 'modified' ? 'modified' : 'person',
            'dir' => $request->query('dir') === 'desc' ? 'desc' : 'asc',
        ];

        $rows = $cards->all()
            ->when($filters['search'] !== '', fn ($rows) => $rows->filter(fn (array $row) => mb_stripos($row['person'], $filters['search']) !== false))
            ->sortBy(fn (array $row) => mb_strtolower($row[$filters['sort']]), SORT_NATURAL, $filters['dir'] === 'desc')
            ->values();

        $page = LengthAwarePaginator::resolveCurrentPage();
        $paginator = (new LengthAwarePaginator($rows->forPage($page, self::PER_PAGE)->values(), $rows->count(), self::PER_PAGE, $page, ['path' => $request->url()]))
            ->withQueryString();

        return Inertia::render('GreenCard/Index', [
            'cards' => $paginator,
            'filters' => $filters,
        ]);
    }

    /**
     * The image of one card, shown inline (or downloaded with `?download=1`).
     */
    public function show(Request $request, GreenCards $cards): StreamedResponse
    {
        $file = (string) $request->query('name');
        abort_unless($cards->exists($file), 404);

        AuditLog::record($request->boolean('download') ? 'greencard.downloaded' : 'greencard.viewed', after: ['file' => $file]);

        return Storage::disk(GreenCards::DISK)->response($file, $file, [
            'Cache-Control' => 'private, max-age=300',
            'X-Content-Type-Options' => 'nosniff',
        ], $request->boolean('download') ? 'attachment' : 'inline');
    }
}
