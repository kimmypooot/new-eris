<?php

/**
 * Settings of the HGE (Honor Graduate Eligibility, Latin Honor) module. Keys
 * and tool paths come from the environment only; nothing secret has a default.
 */
return [

    // AI extraction: one entry per key slot, tried in the order given
    // (provider: gemini or claude). Slots without a key are skipped.
    'ai' => [
        'slots' => [
            ['provider' => env('HGE_AI_PROVIDER_1', 'gemini'), 'key' => env('HGE_AI_KEY_1'), 'expires' => env('HGE_AI_EXPIRY_1')],
            ['provider' => env('HGE_AI_PROVIDER_2', 'gemini'), 'key' => env('HGE_AI_KEY_2'), 'expires' => env('HGE_AI_EXPIRY_2')],
            ['provider' => env('HGE_AI_PROVIDER_3', 'gemini'), 'key' => env('HGE_AI_KEY_3'), 'expires' => env('HGE_AI_EXPIRY_3')],
            ['provider' => env('HGE_AI_PROVIDER_4', 'gemini'), 'key' => env('HGE_AI_KEY_4'), 'expires' => env('HGE_AI_EXPIRY_4')],
            ['provider' => env('HGE_AI_PROVIDER_5', 'claude'), 'key' => env('HGE_AI_KEY_5'), 'expires' => env('HGE_AI_EXPIRY_5')],
        ],
        'gemini_model' => env('HGE_GEMINI_MODEL'),
        'claude_model' => env('HGE_CLAUDE_MODEL', 'claude-sonnet-5-5'),
        'chunk_page_size' => (int) env('HGE_AI_CHUNK_PAGES', 2),
    ],

    // The queue connection that runs the extraction jobs (see config/queue.php).
    // Set it to `sync` to extract inside the web request instead of a worker.
    'queue' => [
        'connection' => env('HGE_QUEUE_CONNECTION', 'hge'),
    ],

    // Command-line tools: Ghostscript (PDF page count and slicing, OCR rasterising)
    // and Tesseract (OCR).
    'tools' => [
        'ghostscript' => env('HGE_GHOSTSCRIPT_PATH'),
        'tesseract' => env('HGE_TESSERACT_PATH'),
    ],

    // The legacy HGE database, read by the import command only. Never written to.
    'legacy' => [
        'database' => env('HGE_LEGACY_DB_DATABASE'),
    ],

];
