<?php

use App\Http\Controllers\ImisSummaryController;
use Illuminate\Support\Facades\Route;

// The IMIS Executive Dashboard feed (new-imis docs/executive-feed.md): its own
// bearer-token check (IMIS_FEED_KEY), not an IMIS session.
Route::get('imis/summary', ImisSummaryController::class)->middleware('throttle:30,1')->name('imis.summary');
