<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cross-Origin Resource Sharing (CORS) Configuration
    |--------------------------------------------------------------------------
    |
    | The Nuxt frontend and Flutter mobile app call this API from a different
    | origin/port, so every /api/* route needs CORS headers. Auth uses Sanctum
    | Bearer tokens (not cookies), so supports_credentials stays false.
    |
    | storage/* is included too: field-submission photos/signatures are
    | plain <img>/network-image URLs on that disk, and Flutter Web's
    | CanvasKit renderer decodes them via a real cross-origin fetch() (unlike
    | a browser's native <img> tag, which doesn't need CORS just to display)
    | — without this, every photo/signature silently fails to load in the
    | Flutter Web dev build with "statusCode: 0". Native Android/iOS builds
    | never hit this at all; CORS is a browser-only concept.
    |
    */

    'paths' => ['api/*', 'sanctum/csrf-cookie', 'storage/*'],

    'allowed_methods' => ['*'],

    'allowed_origins' => array_filter(explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:3000,http://localhost:8080'))),

    // `flutter run -d chrome` binds the Flutter web dev server to a random
    // port every launch (seen so far: 49972, 64815...) — a fixed origin list
    // can never keep up, so any localhost/127.0.0.1 port is allowed here
    // instead. Dev-only: production origins stay pinned via CORS_ALLOWED_ORIGINS.
    'allowed_origins_patterns' => [
        '#^http://localhost:\d+$#',
        '#^http://127\.0\.0\.1:\d+$#',
    ],

    'allowed_headers' => ['*'],

    'exposed_headers' => [],

    'max_age' => 0,

    'supports_credentials' => false,

];
