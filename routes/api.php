<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\DashboardOverviewController;
use App\Http\Controllers\Api\ExternalWorkOrderController;
use App\Http\Controllers\Api\IssueAnalysisController;
use App\Http\Controllers\Api\IssueController;
use App\Http\Controllers\Api\IssueSeverityController;
use App\Http\Controllers\Api\RecentActivityController;
use App\Http\Controllers\Api\ServiceController;
use App\Http\Controllers\Api\SiteController;
use App\Http\Controllers\Api\SiteStockController;
use App\Http\Controllers\Api\SparePartController;
use App\Http\Controllers\Api\StockMovementController;
use App\Http\Controllers\Api\StockTransferController;
use App\Http\Controllers\Api\TechnicianWorkOrderController;
use App\Http\Controllers\Api\UserController;
use App\Http\Controllers\Api\V1\AssetController;
use App\Http\Controllers\Api\V1\AssetServiceController;
use App\Http\Controllers\Api\WorkOrderController;
use App\Http\Controllers\Api\WorkOrderPartController;
use App\Http\Middleware\EnsureInventoryRouteIdsFitInteger;
use Illuminate\Support\Facades\Route;

Route::middleware(['auth:sanctum', 'active'])
    ->group(function (): void {
        // Authentication
        Route::get('me', [AuthController::class, 'me']);

        Route::get('dashboard/recent-activity', RecentActivityController::class)
            ->name('dashboard.recent-activity');

        // Issues
        Route::post('issues', [IssueController::class, 'store'])
            ->name('issues.store');
        Route::get('issues', [IssueController::class, 'index'])
            ->name('issues.index');
        Route::get('my-issues', [IssueController::class, 'myIssues'])
            ->name('issues.mine');
        Route::get('issues/{issue}', [IssueController::class, 'show'])
            ->whereNumber('issue')
            ->name('issues.show');

        Route::get('assets/{asset}/issues', [IssueController::class, 'assetHistory'])
            ->whereNumber('asset')
            ->name('assets.issues.index');

        // AI Analysis
        Route::post('issues/{issue}/analyze', [IssueAnalysisController::class, 'analyze'])
            ->whereNumber('issue')
            ->name('issues.analyze');

        Route::patch('issues/{issue}/severity', [IssueSeverityController::class, 'update'])
            ->whereNumber('issue')
            ->name('issues.severity.update');

        // Work Orders
        Route::post('/work-orders', [WorkOrderController::class, 'store'])
            ->name('work-orders.store');

        Route::patch('/work-orders/{id}/assign', [WorkOrderController::class, 'assign'])
            ->whereNumber('id')
            ->name('work-orders.assign');

        Route::get('/work-orders', [WorkOrderController::class, 'index'])
            ->name('work-orders.index');

        Route::get('my-work-orders', [TechnicianWorkOrderController::class, 'index'])
            ->name('work-orders.mine');
        Route::get('work-orders/{workOrder}', [TechnicianWorkOrderController::class, 'show'])
            ->whereNumber('workOrder')
            ->name('work-orders.show');
        Route::patch('work-orders/{workOrder}/notes', [TechnicianWorkOrderController::class, 'updateNotes'])
            ->whereNumber('workOrder')
            ->name('work-orders.notes.update');
        Route::patch('work-orders/{workOrder}/status', [TechnicianWorkOrderController::class, 'updateStatus'])
            ->whereNumber('workOrder')
            ->name('work-orders.status.update');

        Route::patch('work-orders/{workOrder}/external', [ExternalWorkOrderController::class, 'update'])
            ->whereNumber('workOrder')
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->name('work-orders.external.update');

        Route::post('work-orders/{workOrder}/parts-consumption', [WorkOrderPartController::class, 'store'])
            ->whereNumber('workOrder')
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->name('work-orders.parts-consumption.store');

        // Dashboard
        Route::get('dashboard/overview', DashboardOverviewController::class)
            ->name('dashboard.overview');

        // Sites
        Route::get('sites', [SiteController::class, 'index']);
        Route::post('sites', [SiteController::class, 'store']);
        Route::get('sites/{site}', [SiteController::class, 'show']);
        Route::patch('sites/{site}', [SiteController::class, 'update']);
        Route::get('sites/{site}/stock', [SiteStockController::class, 'index'])
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->whereNumber('site')->name('sites.stock.index');
        Route::patch('sites/{site}/stock/{sparePart}', [SiteStockController::class, 'update'])
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->whereNumber(['site', 'sparePart'])->name('sites.stock.update');
        Route::get('sites/{site}/stock-movements', [StockMovementController::class, 'index'])
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->whereNumber('site')->name('sites.stock-movements.index');
        Route::post('sites/{site}/stock-movements', [StockMovementController::class, 'store'])
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->whereNumber('site')->name('sites.stock-movements.store');
        Route::post('stock-transfers', [StockTransferController::class, 'store'])->name('stock-transfers.store');

        // Spare Parts
        Route::get('spare-parts', [SparePartController::class, 'index'])->name('spare-parts.index');
        Route::post('spare-parts', [SparePartController::class, 'store'])->name('spare-parts.store');
        Route::get('spare-parts/{sparePart}', [SparePartController::class, 'show'])
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->whereNumber('sparePart')->name('spare-parts.show');
        Route::patch('spare-parts/{sparePart}', [SparePartController::class, 'update'])
            ->middleware(EnsureInventoryRouteIdsFitInteger::class)
            ->whereNumber('sparePart')->name('spare-parts.update');

        // Assets
        Route::get('assets/{asset}/maintenance-history', [WorkOrderController::class, 'assetMaintenanceHistory'])
            ->whereNumber('asset')
            ->name('assets.maintenance-history.index');

        Route::apiResource('assets', AssetController::class)
            ->only(['index', 'store', 'show'])
            ->where(['asset' => '[0-9]+']);

        Route::patch('assets/{asset}', [AssetController::class, 'update'])
            ->whereNumber('asset')
            ->name('assets.update');

        Route::post(
            'assets/{asset}/services',
            [AssetServiceController::class, 'store'],
        )
            ->whereNumber('asset')
            ->name('assets.services.store');

        Route::delete(
            'assets/{asset}/services/{service}',
            [AssetServiceController::class, 'destroy'],
        )
            ->whereNumber('asset')
            ->whereNumber('service')
            ->name('assets.services.destroy');
    });

Route::middleware(['auth:sanctum', 'active'])->group(function (): void {
    // Users
    Route::get('users', [UserController::class, 'index']);
    Route::post('users', [UserController::class, 'store']);
    Route::get('users/{user}', [UserController::class, 'show'])->whereNumber('user');
    Route::patch('users/{user}', [UserController::class, 'update'])->whereNumber('user');
    Route::patch('users/{user}/status', [UserController::class, 'updateStatus'])->whereNumber('user');

    // Services
    Route::get('services', [ServiceController::class, 'index']);
    Route::post('services', [ServiceController::class, 'store']);
    Route::get('services/{service}', [ServiceController::class, 'show'])->whereNumber('service');
    Route::patch('services/{service}', [ServiceController::class, 'update'])->whereNumber('service');
});
