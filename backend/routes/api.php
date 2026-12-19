<?php

use App\Http\Controllers\Api\AdminAuthController;
use App\Http\Controllers\Api\AdminDashboardController;
use App\Http\Controllers\Api\AdminRobuxWorkerController;
use App\Http\Controllers\Api\AdminWaBotController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\RobuxWorkerWebhookController;
use App\Http\Controllers\Api\StoreController;
use App\Http\Controllers\Api\SumoPodPaymentController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| REMIBLOX Public Storefront API
|--------------------------------------------------------------------------
*/
Route::get('/store/bootstrap', [StoreController::class, 'bootstrap'])
    ->middleware('throttle:120,1,store_bootstrap');
Route::get('/store/banner/{filename}', [StoreController::class, 'communityBanner'])
    ->where('filename', '[A-Za-z0-9_-]+\.(jpg|jpeg|png|webp)')
    ->middleware('throttle:120,1,store_banner');
Route::post('/store/visit', [StoreController::class, 'recordVisit'])
    ->middleware('throttle:60,1,store_visit');
Route::get('/roblox/lookup', [StoreController::class, 'robloxLookup'])
    ->middleware('throttle:60,1,roblox_lookup');
Route::post('/reviews', [StoreController::class, 'submitReview'])
    ->middleware('throttle:5,1,submit_review');

Route::post('/orders', [OrderController::class, 'store'])
    ->middleware('throttle:6,1,create_order');
Route::get('/orders/track', [OrderController::class, 'track'])
    ->middleware('throttle:30,1,track_order');
Route::get('/orders/{orderCode}/payment-status', [SumoPodPaymentController::class, 'checkStatus'])
    ->middleware('throttle:60,1,order_status');
Route::get('/orders/{orderCode}/proof/{filename}', [SumoPodPaymentController::class, 'orderProof'])
    ->middleware('throttle:60,1,order_proof');

/*
|--------------------------------------------------------------------------
| SumoPod Managed Payment & Robux Worker Webhooks
|--------------------------------------------------------------------------
*/
Route::post('/payments/sumopod/webhook', [SumoPodPaymentController::class, 'webhook'])
    ->middleware('throttle:120,1,sumopod_webhook');
Route::post('/webhooks/robux-worker', [RobuxWorkerWebhookController::class, 'handle'])
    ->middleware('throttle:120,1,worker_webhook');

/*
|--------------------------------------------------------------------------
| REMIBLOX Protected Admin API (Laravel Sanctum + Admin Role)
|--------------------------------------------------------------------------
*/
Route::post('/admin/login', [AdminAuthController::class, 'login'])
    ->middleware('throttle:5,1,admin_login');

Route::middleware(['auth:sanctum', 'admin'])
    ->prefix('admin')
    ->group(function () {
        Route::get('/me', [AdminAuthController::class, 'me']);
        Route::post('/logout', [AdminAuthController::class, 'logout']);

        Route::get('/dashboard', [AdminDashboardController::class, 'dashboard']);

        Route::patch('/orders/{orderCode}/status', [AdminDashboardController::class, 'updateOrderStatus']);
        Route::post('/orders/{orderCode}/dispatch-worker', [AdminRobuxWorkerController::class, 'dispatchOrder']);
        Route::delete('/orders/{orderCode}', [AdminDashboardController::class, 'deleteOrder']);

        Route::put('/settings', [AdminDashboardController::class, 'updateSettings']);
        Route::put('/community-popup', [AdminDashboardController::class, 'updateCommunityPopup']);
        Route::post('/community-banner', [AdminDashboardController::class, 'uploadCommunityBanner']);
        Route::put('/profit-config', [AdminDashboardController::class, 'updateProfitConfig']);
        Route::post('/stock-batches', [AdminDashboardController::class, 'createStockBatch']);
        Route::delete('/stock-batches/{batchId}', [AdminDashboardController::class, 'deleteStockBatch']);
        Route::put('/sumopod-webhook', [AdminDashboardController::class, 'updateSumopodWebhook']);
        Route::put('/packages/{pkgCode}', [AdminDashboardController::class, 'updatePackage']);
        Route::post('/settings/reset', [AdminDashboardController::class, 'resetConfig']);

        Route::post('/promos', [AdminDashboardController::class, 'createPromo']);
        Route::delete('/promos/{code}', [AdminDashboardController::class, 'deletePromo']);

        Route::patch('/reviews/{reviewId}/visibility', [AdminDashboardController::class, 'updateReviewVisibility']);
        Route::delete('/reviews/{reviewId}', [AdminDashboardController::class, 'deleteReview']);

        // Isolated REMIBLOX Robux Worker (Pure Roblox Web API on Port 3003)
        Route::prefix('robux-worker')->group(function () {
            Route::get('/status', [AdminRobuxWorkerController::class, 'status']);
            Route::post('/toggle-auto', [AdminRobuxWorkerController::class, 'toggleAuto']);
            Route::get('/proof/{id}', [AdminRobuxWorkerController::class, 'proof']);
            Route::post('/refresh/{name}', [AdminRobuxWorkerController::class, 'refresh']);
            Route::post('/action/{name}', [AdminRobuxWorkerController::class, 'action']);
            Route::post('/send', [AdminRobuxWorkerController::class, 'send']);
            Route::get('/transactions/{name}', [AdminRobuxWorkerController::class, 'transactions']);
            Route::post('/transactions/{name}/sync', [AdminRobuxWorkerController::class, 'syncTransactions']);
            Route::post('/cookie/{name}', [AdminRobuxWorkerController::class, 'saveCookie']);
            Route::delete('/cookie/{name}', [AdminRobuxWorkerController::class, 'deleteCookie']);
            Route::post('/web-accounts', [AdminRobuxWorkerController::class, 'createWebAccount']);
            Route::delete('/web-accounts/{name}', [AdminRobuxWorkerController::class, 'deleteWebAccount']);
        });

        // Isolated REMIBLOX WhatsApp Bot (Baileys Anti-Disconnect on Port 3004)
        Route::prefix('wa-bot')->group(function () {
            Route::get('/status', [AdminWaBotController::class, 'status']);
            Route::post('/pairing-code', [AdminWaBotController::class, 'pairingCode']);
            Route::put('/admin-numbers', [AdminWaBotController::class, 'updateAdminNumbers']);
            Route::post('/reconnect', [AdminWaBotController::class, 'reconnect']);
            Route::post('/logout', [AdminWaBotController::class, 'logout']);
            Route::post('/test', [AdminWaBotController::class, 'testMessage']);
        });
    });
