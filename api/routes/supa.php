<?php

use App\Supa\Http\RestController;
use App\Supa\Http\SupaAuth;
use Illuminate\Support\Facades\Route;

// Supabase-compatible API (same paths supabase-js calls), mounted under /api by the cPanel shim.
Route::middleware([SupaAuth::class])->group(function () {
    Route::match(['GET', 'HEAD', 'POST'], 'rest/v1/rpc/{fn}', [RestController::class, 'rpc'])->where('fn', '[A-Za-z0-9_]+');
    Route::match(['GET', 'HEAD', 'POST', 'PATCH', 'DELETE'], 'rest/v1/{table}', [RestController::class, 'table'])->where('table', '[A-Za-z0-9_]+');
});
