<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\V1\AssetController;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'active'])->get('/me', [AuthController::class, 'me']);

Route::prefix('v1')
    ->middleware(['auth:sanctum', 'active'])
    ->group(function (): void {
        Route::apiResource('assets', AssetController::class)
            ->only(['index', 'store', 'show'])
            ->where(['asset' => '[0-9]+']);

        Route::patch('assets/{asset}', [AssetController::class, 'update'])
            ->whereNumber('asset')
            ->name('assets.update');
    });

Route::middleware(['auth:sanctum', 'active'])->group(function () {
    Route::get('/sites', [SiteController::class, 'index']);
    Route::post('/sites', [SiteController::class, 'store']);
    Route::get('/sites/{site}', [SiteController::class, 'show']);
    Route::patch('/sites/{site}', [SiteController::class, 'update']);
});
