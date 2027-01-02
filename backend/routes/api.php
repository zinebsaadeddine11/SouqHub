<?php

use App\Http\Controllers\Api\AddressController;
use App\Http\Controllers\Api\AdminController;
use App\Http\Controllers\Api\AfterSalesController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CarrierWebhookController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\DisputeMessageController;
use App\Http\Controllers\Api\OrderController;
use App\Http\Controllers\Api\PaymentWebhookController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\SandboxPaymentController;
use App\Http\Controllers\Api\SellerCatalogController;
use App\Http\Controllers\Api\SellerController;
use App\Http\Controllers\Api\SimulatorController;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function (): void {
    Route::post('/webhooks/carrier', CarrierWebhookController::class)->middleware('webhook.signature:carrier');
    Route::post('/webhooks/payment', PaymentWebhookController::class)->middleware('webhook.signature:payment');
    Route::get('/products', [CatalogController::class, 'index']);
    Route::get('/products/suggest', [CatalogController::class, 'suggest']);
    Route::get('/categories', [CatalogController::class, 'categories']);
    Route::get('/product-images/{productId}', [SellerCatalogController::class, 'image']);
    Route::post('/checkout/preview', [OrderController::class, 'preview'])->middleware('throttle:60,1');
    Route::get('/variants/{variantId}', [CatalogController::class, 'detail']);
    Route::get('/variants/{variantId}/reviews', [ReviewController::class, 'index']);
    Route::get('/auth/google/config', [AuthController::class, 'googleConfig']);
    Route::post('/auth/google', [AuthController::class, 'google'])->middleware('throttle:10,1');
    Route::post('/auth/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
    Route::post('/auth/verification/resend', [AuthController::class, 'resendVerification'])->middleware('throttle:5,1,email-resend:');
    Route::post('/auth/verification/code', [AuthController::class, 'verifyCode'])->middleware('throttle:10,1,email-code:');
    Route::get('/auth/verify/{id}/{hash}', [AuthController::class, 'verifyEmail'])->middleware(['signed', 'throttle:10,1'])->name('verification.verify');
    Route::post('/auth/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
    Route::post('/auth/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

    Route::middleware(['auth:sanctum', 'google.identity'])->group(function (): void {
        Route::get('/addresses', [AddressController::class, 'index']);
        Route::post('/addresses', [AddressController::class, 'store']);
        Route::patch('/addresses/{id}', [AddressController::class, 'update']);
        Route::delete('/addresses/{id}', [AddressController::class, 'destroy']);

        Route::post('/lines/{lineId}/reviews', [ReviewController::class, 'store'])->middleware('throttle:10,1');
        Route::get('/seller/reviews', [ReviewController::class, 'sellerIndex']);
        Route::get('/admin/review-reports', [ReviewController::class, 'moderationIndex']);
        Route::post('/admin/review-reports/{id}/resolve', [ReviewController::class, 'moderate']);
        Route::post('/reviews/{id}/reply', [ReviewController::class, 'reply'])->middleware('throttle:20,1');
        Route::post('/reviews/{id}/report', [ReviewController::class, 'report'])->middleware('throttle:10,1');

        Route::get('/disputes/{id}/messages', [DisputeMessageController::class, 'index']);
        Route::post('/disputes/{id}/messages', [DisputeMessageController::class, 'store'])->middleware('throttle:30,1');
        Route::get('/disputes/{id}/messages/{messageId}/attachment', [DisputeMessageController::class, 'attachment']);

        Route::post('/lines/{lineId}/returns', [AfterSalesController::class, 'requestReturn']);
        Route::get('/returns/{id}/label', [AfterSalesController::class, 'label']);
        Route::post('/returns/{id}/accept', [AfterSalesController::class, 'acceptReturn']);
        Route::post('/returns/{id}/receive', [AfterSalesController::class, 'receiveReturn']);
        Route::post('/sub-orders/{subId}/disputes', [AfterSalesController::class, 'openDispute']);

        Route::get('/admin/dashboard', [AdminController::class, 'dashboard']);
        Route::post('/admin/sellers/{id}/decision', [AdminController::class, 'decideSeller']);
        Route::post('/admin/disputes/{id}/resolve', [AdminController::class, 'resolveDispute']);
        Route::post('/admin/escrow/release', [AdminController::class, 'releaseEscrow']);
        Route::post('/admin/sandbox/release-escrow', [AdminController::class, 'sandboxReleaseEscrow']);
        Route::get('/admin/ledger/export', [AdminController::class, 'exportLedger']);

        Route::get('/seller/products', [SellerCatalogController::class, 'index']);
        Route::post('/seller/products', [SellerCatalogController::class, 'create']);
        Route::post('/seller/products/{productId}/image', [SellerCatalogController::class, 'uploadImage'])->middleware('throttle:20,1');
        Route::post('/seller/products/{productId}/variants', [SellerCatalogController::class, 'addVariant']);
        Route::patch('/seller/variants/{id}', [SellerCatalogController::class, 'update']);

        Route::get('/seller/collaborators', [SellerController::class, 'collaborators']);
        Route::post('/seller/collaborators', [SellerController::class, 'addCollaborator']);
        Route::delete('/seller/collaborators/{id}', [SellerController::class, 'removeCollaborator']);

        Route::get('/seller/application', [SellerController::class, 'application']);
        Route::post('/seller/apply', [SellerController::class, 'apply']);
        Route::post('/seller/onboarding/draft', [SellerController::class, 'saveDraft']);
        Route::post('/seller/onboarding/documents', [SellerController::class, 'uploadDocument'])->middleware('throttle:20,1');
        Route::post('/seller/onboarding/submit', [SellerController::class, 'submitOnboarding']);
        Route::get('/seller/kyc-documents/{docId}', [SellerController::class, 'downloadKycDocument']);

        Route::get('/seller/profile', [SellerController::class, 'profile']);
        Route::patch('/seller/profile', [SellerController::class, 'updateProfile']);
        Route::get('/seller/orders', [SellerController::class, 'orders']);
        Route::post('/seller/orders/{id}/advance', [SellerController::class, 'advance']);

        Route::post('/payments/sandbox/{orderId}/confirm', [SandboxPaymentController::class, 'confirm']);
        Route::post('/simulator/payments/{orderId}', [SimulatorController::class, 'payment']);
        Route::post('/simulator/carrier/{subOrderId}', [SimulatorController::class, 'carrier']);
        Route::post('/sandbox/carrier/{subOrderId}', [SimulatorController::class, 'sandboxCarrier']);

        Route::post('/sub-orders/{id}/cancel', [OrderController::class, 'cancel']);
        Route::post('/checkout', [OrderController::class, 'create']);
        Route::get('/orders', [OrderController::class, 'index']);
        Route::get('/auth/me', [AuthController::class, 'me']);
        Route::post('/auth/logout', [AuthController::class, 'logout']);
    });
});
