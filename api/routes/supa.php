<?php

use App\Supa\Http\AuthController;
use App\Supa\Http\RestController;
use App\Supa\Http\SupaAuth;
use Illuminate\Support\Facades\Route;

// Supabase-compatible API (same paths supabase-js calls), mounted under /api by the cPanel shim.
Route::middleware([SupaAuth::class])->group(function () {
    Route::match(['GET', 'HEAD', 'POST'], 'rest/v1/rpc/{fn}', [RestController::class, 'rpc'])->where('fn', '[A-Za-z0-9_]+');
    Route::match(['GET', 'HEAD', 'POST', 'PATCH', 'DELETE'], 'rest/v1/{table}', [RestController::class, 'table'])->where('table', '[A-Za-z0-9_]+');

    Route::post('realtime/v1/poll', [\App\Supa\Http\RealtimeController::class, 'poll']);

    Route::post('auth/v1/token', [AuthController::class, 'token']);
    Route::get('auth/v1/user', [AuthController::class, 'getUser']);
    Route::put('auth/v1/user', [AuthController::class, 'updateUser']);
    Route::post('auth/v1/logout', [AuthController::class, 'logout']);
    Route::post('auth/v1/recover', [AuthController::class, 'recover']);
    Route::get('auth/v1/settings', [AuthController::class, 'settings']);
});
// /verify is opened from the e-mail link in a plain browser tab (no apikey/bearer).
Route::get('auth/v1/verify', [AuthController::class, 'verify']);
Route::get('auth/v1/health', fn () => response()->json(['version' => 'naturalcare-gotrue-compat', 'name' => 'GoTrue', 'description' => 'GoTrue-compatible auth']));

// Edge Functions runtime replacement (each function authenticates the caller itself; the originals
// were deployed with verify_jwt=false).
Route::any('functions/v1/{name}/{rest?}', \App\Http\Controllers\EdgeController::class)->where(['name' => '[a-z0-9-]+', 'rest' => '.*']);
