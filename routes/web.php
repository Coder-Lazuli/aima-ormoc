<?php

use App\Http\Controllers\AccountLinkController;
use App\Http\Controllers\LocationController;
use App\Http\Controllers\PublicFacilityController;
use App\Http\Controllers\PublicHomeController;
use App\Http\Controllers\PublicRequestController;
use App\Support\TermsDocument;
use Illuminate\Support\Facades\Route;
use Inertia\Inertia;

Route::get('/', [PublicHomeController::class, 'index'])->name('home');

Route::get('blood-drives', [PublicHomeController::class, 'bloodDrives'])
    ->middleware('throttle:60,1')
    ->name('blood-drives.index');

Route::get('blood-drives/{drive}', [PublicHomeController::class, 'bloodDrive'])
    ->whereNumber('drive')
    ->middleware('throttle:60,1')
    ->name('blood-drives.show');

/*
 * R5.4: the public facility directory and one facility's live scarcity.
 *
 * Replaces a directory that was six hardcoded facilities in landingData.ts.
 * Real scarcity beside invented facilities would be actively misleading — the
 * whole value of "Critical low supply — 0 units left" is that it is true of the
 * shelf you are about to walk into.
 *
 * Served by PublicFacilityRead, which delegates every threshold decision to the
 * same FacilityScarcity the staff and peer surfaces use, so there is no second
 * derivation of R5.4 to keep in step. Nothing is cached: the page is the shelf
 * as it stands when it is opened.
 */
Route::get('facilities', [PublicFacilityController::class, 'index'])
    ->middleware('throttle:60,1')
    ->name('facilities.index');

/**
 * BsfVerified's route key is its slug, so this is the facility's readable name
 * rather than a numeric id.
 */
Route::get('facilities/{slug}', [PublicFacilityController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('facilities.show');

Route::get('/about-us', function () {
    return Inertia::render('about-us');
})->name('about-us');

Route::get('/faq', function () {
    return Inertia::render('faq');
})->name('faq');

Route::get('/donation-guide', function () {
    return Inertia::render('donation-guide');
})->name('donation-guide');

Route::get('/install-app', function () {
    return Inertia::render('install-app');
})->name('install-app');

/*
 * The Terms and Conditions is one legal document with one source of truth:
 * docs/terms-and-conditions.md (rendered by App\Support\TermsDocument).
 *
 * The rendered HTML is passed down as a prop rather than re-typed as JSX in
 * the page. Keeping a second hand-maintained copy of the wording is what let
 * the public page silently drift out of date when the document was condensed —
 * it was still serving content that no longer existed in the canonical text.
 * There is nothing for an editor to forget to update now.
 */
Route::get('/terms', function () {
    return Inertia::render('terms', [
        'termsHtml' => TermsDocument::html(),
        'sections' => TermsDocument::sections(),
    ]);
})->name('terms');

/*
 * R7.4: a request's aggregate progress, addressed by its reference.
 *
 * Deliberately outside the `auth` group and deliberately not checking who is
 * signed in. The card is the only mechanism by which a patient's family learns
 * whether help is still needed, so it must not require an account - and since
 * nothing branches on the viewer, an authenticated staff member opening the URL
 * sees exactly the anonymous card.
 *
 * Published pending requests from active verified facilities are discoverable;
 * unpublished and unknown references remain indistinguishable.
 *
 * Throttled because the reference space is UUIDs and this is the one
 * reference-addressed public surface; the limit is loose enough that a family
 * refreshing through a slow connection is never caught by it.
 */
Route::get('requests', [PublicRequestController::class, 'index'])
    ->middleware('throttle:60,1')
    ->name('requests.index');

Route::get('requests/{reference}', [PublicRequestController::class, 'show'])
    ->middleware('throttle:60,1')
    ->name('requests.progress');

// The donor feed lives in the donor panel, behind the same gates as the rest of
// it — a donor's own dashboard is the audience for "requests like mine", and it
// inherits Terms, device-trust, reactivation, suspension and forced-password
// handling rather than restating any of them.
Route::middleware(['auth', 'device.trust', 'require.password.change'])->group(function () {
    Route::get('dashboard', [PublicHomeController::class, 'index'])->name('dashboard');
});

// R1.16: lazy per-province data for the address picker. It answers anyone signed
// in, on whichever guard: app admins sign in on `web`, facility staff on
// `facility` and donors on `donor`, and a plain `auth` would only see `web`.
// It carries nothing but the public list of places.
Route::get('/locations/province', [LocationController::class, 'province'])
    ->middleware(['auth:web,facility,donor', 'throttle:120,1'])
    ->name('locations.province');

// R1.17 / R1.9 / R1.21: the password reset link, for a first password and a reset. Public by design:
// the single-use token in the URL is the credential. Opening a link only shows
// the form; the token is consumed by the POST.
Route::middleware('throttle:30,1')->group(function () {
    Route::get('/password/reset/{token}', [AccountLinkController::class, 'show'])->name('account-link.reset');
    Route::post('/password/reset/{token}', [AccountLinkController::class, 'submit'])->middleware('throttle:10,1,account-link-submit')->name('account-link.reset.submit');

    Route::get('/account-link', [AccountLinkController::class, 'showRequest'])->name('account-link.request');
    Route::post('/account-link', [AccountLinkController::class, 'submitRequest'])->middleware('throttle:10,1,account-link-request')->name('account-link.request.submit');

    // R1.9: a mobile number is sent a 6-digit code, not a link: the page that asks for the code, then the one that
    // asks for the new password once the code was right.
    Route::get('/password/code', [AccountLinkController::class, 'showCode'])->name('account-link.code');
    Route::post('/password/code', [AccountLinkController::class, 'submitCode'])->middleware('throttle:10,1,account-code-submit')->name('account-link.code.submit');
    Route::get('/password/code/password', [AccountLinkController::class, 'showNewPassword'])->name('account-link.code.password');
    Route::post('/password/code/password', [AccountLinkController::class, 'submitNewPassword'])->middleware('throttle:10,1,account-code-password')->name('account-link.code.password.submit');
});
