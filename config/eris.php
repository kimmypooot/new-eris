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

    // HGE Latin Honor, run as its own system under IMIS. Use the IMIS launch URL of the HGE
    // application so the person arrives signed in; shown while the HGE feature is off.
    'hge_url' => env('ERIS_HGE_URL'),

    /*
    | Features an administrator can switch on or off (Feature Settings page).
    | The key is the prefix of the module keys it covers (`hge` covers
    | `hge.lookup`, `hge.upload`, ...). `default` applies until an
    | administrator saves a choice.
    */
    'features' => [
        'hge' => [
            'label' => 'HGE Latin Honor',
            'description' => 'The Latin Honor graduate database inside ERIS. Switched off while HGE runs as its own system under IMIS; the data and code are kept.',
            'default' => (bool) env('ERIS_FEATURE_HGE', false),
        ],
    ],

];
