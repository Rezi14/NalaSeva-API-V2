<?php

use App\Http\Controllers\Api\OpenApiController;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return response()->json([
        'status' => 'ok',
        'service' => 'NalaSeva API V2',
        'docs' => url('/docs/api'),
    ]);
});

Route::get('/docs/api', [OpenApiController::class, 'ui']);
