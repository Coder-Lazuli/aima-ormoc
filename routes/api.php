<?php

use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\BloodDriveController;
use App\Http\Controllers\Api\BloodRequestController;
use App\Http\Controllers\Api\ContactController;
use App\Http\Controllers\Api\DonorProfileController;
use App\Http\Controllers\Api\DonorRequestController;
use App\Http\Controllers\Api\FacilityController;
use App\Http\Controllers\Api\HelpController;
use App\Http\Controllers\Api\LocationSharingController;
use App\Http\Controllers\Api\NotificationChoicesController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\PasswordController;
use App\Http\Controllers\Api\PushTokenController;
use App\Http\Controllers\Api\TermsController;
use App\Http\Middleware\RequireApiDonorReactivation;
use App\Http\Middleware\RequireApiTermsAcceptance;
use App\Http\Middleware\VerifyTrustedApiDevice;
use Illuminate\Support\Facades\Route;

Route::prefix('v1')->group(function () {
    // Authentication (Public)
    // Limited per email and per temporary token, with one ceiling per address over both (web 10.3).
    Route::post('/auth/login', [AuthController::class, 'login'])->middleware('throttle:donor-api-sign-in');
    Route::post('/auth/verify', [AuthController::class, 'verify'])->middleware('throttle:donor-api-sign-in');
    // Asking for a link to set a new password (R1.9): as limited as the web's request page.
    Route::post('/auth/password-reset', [PasswordController::class, 'requestReset'])->middleware('throttle:10,1');
    // The two steps after it for a mobile number (R1.9): the texted code, then the new password. Limited the same way;
    // the code itself dies after five wrong guesses, whoever sends them.
    Route::post('/auth/password-reset/code', [PasswordController::class, 'confirmCode'])->middleware('throttle:10,1');
    Route::post('/auth/password-reset/password', [PasswordController::class, 'completeReset'])->middleware('throttle:10,1');

    // Public Blood Requests, Blood Drives, & Stations: 60 a minute per address, as the web's public pages (web 10.3).
    Route::middleware('throttle:donor-api-public')->group(function () {
        Route::get('/blood-requests/{reference}', [BloodRequestController::class, 'show']);
        Route::get('/facilities', [FacilityController::class, 'index']);
        // The FAQ and the donation guide: nothing private in them (R6.3's wording is general information).
        Route::get('/help', [HelpController::class, 'show']);
    });

    // Protected Donor Endpoints: every one limited per donor, after the sign-in is known (web 10.3).
    Route::middleware(['auth:sanctum', VerifyTrustedApiDevice::class, 'throttle:donor-api'])->group(function () {
        // The session, the Terms and reactivating: open to a donor who has not yet accepted the Terms (R1.15) and to
        // one who deactivated their access (R2.1), who can do nothing else.
        Route::group([], function () {
            Route::get('/auth/me', [AuthController::class, 'me']);
            Route::post('/auth/logout', [AuthController::class, 'logout']);
            Route::get('/terms', [TermsController::class, 'show']);
            Route::post('/donor/terms/accept', [AuthController::class, 'acceptTerms']);
            Route::post('/donor/reactivate', [DonorProfileController::class, 'reactivate']);
        });

        // Everything else waits for a deactivated donor to reactivate (R2.1), then for the Terms (R1.15).
        Route::middleware([RequireApiDonorReactivation::class, RequireApiTermsAcceptance::class])->group(function () {
            // Trusted devices (R1.13), leaving donor access (R2.1), password and contacts (R1.8, R1.11).
            Route::group([], function () {
                Route::get('/donor/devices', [DonorProfileController::class, 'devices']);
                Route::delete('/donor/devices/{deviceId}', [DonorProfileController::class, 'revokeDevice']);
                Route::post('/donor/deactivate', [DonorProfileController::class, 'deactivate']);
                // Password (R1.8) and contacts (R1.11).
                Route::post('/donor/password', [PasswordController::class, 'change']);
                Route::get('/donor/contacts', [ContactController::class, 'index']);
                // Adding or verifying one (R1.23): a code is sent, then entered. Both sit under the donor limiter above, and the
                // action holds its own: the current password, five codes an hour, five wrong guesses.
                Route::post('/donor/contacts/code', [ContactController::class, 'sendCode']);
                Route::post('/donor/contacts', [ContactController::class, 'store']);
                Route::patch('/donor/contacts/{contact}', [ContactController::class, 'update']);
                Route::delete('/donor/contacts/{contact}', [ContactController::class, 'destroy']);
                // What the donor hears about (R6.4): groups to switch off, and a break.
                Route::put('/donor/push-token', [PushTokenController::class, 'store']);
                Route::delete('/donor/push-token', [PushTokenController::class, 'destroy']);

                Route::get('/donor/notification-choices', [NotificationChoicesController::class, 'show']);
                Route::put('/donor/notification-choices', [NotificationChoicesController::class, 'update']);
                Route::post('/donor/notification-break', [NotificationChoicesController::class, 'startBreak']);
                Route::delete('/donor/notification-break', [NotificationChoicesController::class, 'endBreak']);
            });

            // The donor's feed of open requests, and a request they may open with their own situation and where to give (R7.4's donor tier).
            Route::get('/donor/blood-requests', [DonorRequestController::class, 'index']);
            Route::get('/donor/blood-requests/all', [DonorRequestController::class, 'all']);
            Route::get('/donor/blood-requests/{reference}', [DonorRequestController::class, 'show']);

            // Blood drives and saying whether you will attend (R5.3): signed in, so the donor's own willingness is known.
            Route::get('/blood-drives', [BloodDriveController::class, 'index']);
            Route::get('/blood-drives/{id}', [BloodDriveController::class, 'show']);
            Route::put('/blood-drives/{id}/willingness', [BloodDriveController::class, 'willingness']);

            // Profile & History
            Route::get('/donor/history', [DonorProfileController::class, 'history']);
            Route::get('/donor/history/years', [DonorProfileController::class, 'historyYears']);
            // Recorded details (R4.3) and withdrawing consent (R2.11).
            Route::get('/donor/personal-information', [DonorProfileController::class, 'personalInformation']);
            Route::post('/donor/stop-using-data', [DonorProfileController::class, 'stopUsingData']);
            Route::get('/donor/visit', [DonorProfileController::class, 'currentVisit']);
            Route::get('/donor/eligibility', [DonorProfileController::class, 'eligibility']);
            Route::post('/donor/consent/live-location', [DonorProfileController::class, 'toggleLiveLocation'])->middleware('throttle:donor-api-location-toggle');
            // Live location sharing (R2.4): its state, and reporting a position (the nearest barangay is all that is kept).
            Route::get('/donor/location-sharing', [LocationSharingController::class, 'show']);
            Route::post('/donor/location-sharing/report', [LocationSharingController::class, 'report'])->middleware('throttle:donor-api-location');

            // Notifications
            Route::get('/notifications', [NotificationController::class, 'index']);
            Route::post('/notifications/{id}/read', [NotificationController::class, 'markAsRead']);
            Route::post('/notifications/{id}/unread', [NotificationController::class, 'markAsUnread']);
            Route::post('/notifications/read-all', [NotificationController::class, 'markAllAsRead']);
        });
    });
});
