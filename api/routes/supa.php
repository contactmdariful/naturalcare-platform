<?php

use App\Supa\Http\AuthController;
use App\Supa\Http\RestController;
use App\Supa\Http\SupaAuth;
use Illuminate\Support\Facades\Route;

// Supabase-compatible API (same paths supabase-js calls), mounted under /api by the cPanel shim.
Route::middleware([SupaAuth::class])->group(function () {
    Route::match(['GET', 'HEAD', 'POST'], 'rest/v1/rpc/{fn}', [RestController::class, 'rpc'])->where('fn', '[A-Za-z0-9_]+');
    Route::match(['GET', 'HEAD', 'POST', 'PATCH', 'DELETE'], 'rest/v1/{table}', [RestController::class, 'table'])->where('table', '[A-Za-z0-9_]+');

    // Storage (supabase-js storage-js compatible)
    $st = \App\Supa\Http\StorageController::class;
    Route::post('storage/v1/object/list/{bucket}', [$st, 'list']);
    Route::post('storage/v1/object/sign/{bucket}', [$st, 'signMany']);
    Route::post('storage/v1/object/sign/{bucket}/{path}', [$st, 'signOne'])->where('path', '.*');
    Route::post('storage/v1/object/move', [$st, 'move']);
    Route::post('storage/v1/object/copy', [$st, 'copy']);
    Route::delete('storage/v1/object/{bucket}', [$st, 'remove']);
    Route::delete('storage/v1/object/{bucket}/{path}', [$st, 'remove'])->where('path', '.*');
    Route::get('storage/v1/object/authenticated/{bucket}/{path}', [$st, 'readAuth'])->where('path', '.*');
    Route::post('storage/v1/object/{bucket}/{path}', [$st, 'upload'])->where('path', '.*');
    Route::put('storage/v1/object/{bucket}/{path}', [$st, 'update'])->where('path', '.*');

    Route::post('realtime/v1/poll', [\App\Supa\Http\RealtimeController::class, 'poll']);

    Route::post('auth/v1/token', [AuthController::class, 'token']);
    Route::get('auth/v1/user', [AuthController::class, 'getUser']);
    Route::put('auth/v1/user', [AuthController::class, 'updateUser']);
    Route::post('auth/v1/logout', [AuthController::class, 'logout']);
    Route::post('auth/v1/recover', [AuthController::class, 'recover']);
    Route::get('auth/v1/settings', [AuthController::class, 'settings']);
});
// Anonymous object reads (<img src>): public bucket route and signed-URL route (no apikey/bearer on these).
Route::get('storage/v1/object/public/{bucket}/{path}', [\App\Supa\Http\StorageController::class, 'readPublic'])->where('path', '.*');
Route::get('storage/v1/object/sign/{bucket}/{path}', [\App\Supa\Http\StorageController::class, 'readSigned'])->where('path', '.*');
// /verify is opened from the e-mail link in a plain browser tab (no apikey/bearer).
Route::get('auth/v1/verify', [AuthController::class, 'verify']);
Route::get('auth/v1/health', fn () => response()->json(['version' => 'naturalcare-gotrue-compat', 'name' => 'GoTrue', 'description' => 'GoTrue-compatible auth']));

// Edge Functions runtime replacement (each function authenticates the caller itself; the originals
// were deployed with verify_jwt=false).
Route::any('functions/v1/{name}/{rest?}', \App\Http\Controllers\EdgeController::class)->where(['name' => '[a-z0-9-]+', 'rest' => '.*']);
