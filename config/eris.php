<?php

return [

    // Shown in the About dialog and the sidebar footer.
    'version' => env('ERIS_VERSION', '0.1.0'),

    /*
    | Other systems ERIS links to. PROCTAD and the ESD transaction tracking
    | system (ETTS) are separate apps; a link is left out when its URL is unset.
    */
    'proctad_url' => env('ERIS_PROCTAD_URL'),
    'etts_url' => env('ERIS_ETTS_URL'),

];
