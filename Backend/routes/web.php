<?php

use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;

Route::get('/', function () {
    return response()->json([
        'message' => 'PISE-PP API is running',
        'version' => '1.0.0',
        'documentation' => '/api/docs',
    ]);
});

// Serves the public storage disk (field-submission photos/signatures, etc.)
// through Laravel instead of relying on the public/storage symlink being
// served directly by the web server, so HandleCors (config/cors.php) can
// attach CORS headers — see server.php for why that shortcut is disabled
// for this prefix in the local dev server.
Route::get('/storage/{path}', function (string $path) {
    if (str_contains($path, '..') || ! Storage::disk('public')->exists($path)) {
        abort(404);
    }

    return Storage::disk('public')->response($path);
})->where('path', '.*');
