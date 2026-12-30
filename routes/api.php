<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BeneficiaryController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\IdentityController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PreferencesController;
use App\Http\Controllers\Api\ProtectedPaymentController;
use App\Http\Controllers\Api\SecurityController;
use App\Http\Controllers\Api\SupportController;
use App\Http\Controllers\Api\WalletController;
use App\Http\Middleware\EnsureEmailIsVerified;
use App\Http\Middleware\SandboxOnly;
use Illuminate\Support\Facades\Route;

Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:10,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:10,1');
Route::post('/verification/email/resend', [AuthController::class, 'resendEmailVerification'])->middleware('throttle:10,1');
Route::post('/verification/email/verify', [AuthController::class, 'verifyEmail'])->middleware('throttle:10,1');
Route::post('/password/forgot', [AuthController::class, 'requestPasswordReset'])->middleware('throttle:10,1');
Route::post('/password/reset', [AuthController::class, 'resetPassword'])->middleware('throttle:10,1');

Route::middleware('auth:sanctum')->group(function (): void {
    Route::post('/logout', [AuthController::class, 'logout']);

    Route::middleware(EnsureEmailIsVerified::class)->group(function (): void {
        // Account
        Route::get('/dashboard', [AuthController::class, 'dashboard']);
        Route::put('/profile', [AuthController::class, 'updateProfile']);

        // Identity review is authoritative on the server.
        Route::get('/identity', [IdentityController::class, 'show']);
        Route::post('/identity', [IdentityController::class, 'store'])->middleware('throttle:10,1');
        Route::put('/identity/{user}/review', [IdentityController::class, 'review'])->middleware('throttle:30,1');

        // Notifications and preferences
        Route::get('/notifications', [NotificationController::class, 'index']);
        Route::post('/notifications/read-all', [NotificationController::class, 'markAllRead']);
        Route::post('/notifications/{notification}/read', [NotificationController::class, 'markRead']);
        Route::get('/preferences', [PreferencesController::class, 'show']);
        Route::put('/preferences', [PreferencesController::class, 'update']);

        // Security
        Route::get('/security', [SecurityController::class, 'show']);
        Route::put('/security/pin', [SecurityController::class, 'updatePin'])->middleware('throttle:10,1');
        Route::post('/security/pin/verify', [SecurityController::class, 'verifyPin'])->middleware('throttle:10,1');
        Route::put('/security/biometrics', [SecurityController::class, 'updateBiometrics']);
        Route::get('/security/devices', [SecurityController::class, 'devices']);
        Route::delete('/security/devices/{device}', [SecurityController::class, 'revokeDevice']);

        // Saved payees and support
        Route::get('/beneficiaries', [BeneficiaryController::class, 'index']);
        Route::post('/beneficiaries', [BeneficiaryController::class, 'store']);
        Route::delete('/beneficiaries/{beneficiary}', [BeneficiaryController::class, 'destroy']);
        Route::get('/support/messages', [SupportController::class, 'index']);
        Route::post('/support/messages', [SupportController::class, 'store'])->middleware('throttle:10,1');

        // Closed sets and fee previews
        Route::get('/catalog', [CatalogController::class, 'index']);
        Route::get('/fees/quote', [CatalogController::class, 'quote']);

        Route::middleware(SandboxOnly::class)->group(function (): void {
            Route::get('/transactions', [WalletController::class, 'transactions']);
            Route::get('/transactions/{transaction}', [WalletController::class, 'show']);
            Route::post('/wallet/deposits', [WalletController::class, 'deposit']);
            Route::post('/wallet/transfers', [WalletController::class, 'transfer']);
            Route::post('/wallet/bills', [WalletController::class, 'bill']);

            // Protected payments (conditional settlement). Sandbox only: the licensed
            // partner is simulated and the journal moves sandbox wallet balances.
            Route::get('/protected-payments', [ProtectedPaymentController::class, 'index']);
            Route::post('/protected-payments', [ProtectedPaymentController::class, 'store'])->middleware('throttle:30,1');
            Route::get('/protected-payments/{reference}', [ProtectedPaymentController::class, 'show']);
            Route::get('/protected-payments/{reference}/share', [ProtectedPaymentController::class, 'share']);

            Route::middleware('throttle:60,1')->group(function (): void {
                Route::post('/protected-payments/{reference}/accept', [ProtectedPaymentController::class, 'accept']);
                Route::post('/protected-payments/{reference}/fund', [ProtectedPaymentController::class, 'fund']);
                Route::post('/protected-payments/{reference}/dispatch', [ProtectedPaymentController::class, 'dispatch']);
                Route::post('/protected-payments/{reference}/deliver', [ProtectedPaymentController::class, 'deliver']);
                Route::post('/protected-payments/{reference}/release', [ProtectedPaymentController::class, 'release']);
                Route::post('/protected-payments/{reference}/decline', [ProtectedPaymentController::class, 'decline']);
                Route::post('/protected-payments/{reference}/cancel', [ProtectedPaymentController::class, 'cancel']);
                Route::post('/protected-payments/{reference}/dispute', [ProtectedPaymentController::class, 'dispute']);
                Route::post('/protected-payments/{reference}/dispute/withdraw', [ProtectedPaymentController::class, 'withdrawDispute']);
                Route::post('/protected-payments/{reference}/dispute/decision', [ProtectedPaymentController::class, 'decideDispute']);
            });
        });
    });
});
