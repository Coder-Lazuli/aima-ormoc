<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Third Party Services
    |--------------------------------------------------------------------------
    |
    | This file is for storing the credentials for third party services such
    | as Mailgun, Postmark, AWS and more. This file provides the de facto
    | location for this type of information, allowing packages to have
    | a conventional file to locate the various service credentials.
    |
    */

    // R3.6: address search and reverse lookup for the staff location pickers.
    // The public instance's usage policy applies (about 1 request/second, an
    // identifying User-Agent, no autocomplete); point base_url at a self-hosted
    // instance if that ever stops being enough.
    'nominatim' => [
        'base_url' => env('NOMINATIM_BASE_URL', 'https://nominatim.openstreetmap.org'),
        'user_agent' => env('NOMINATIM_USER_AGENT', 'AimaOrmoc/1.0 (blood bank pilot, Ormoc City)'),
    ],

];
