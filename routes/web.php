<?php

use App\Http\Controllers\Auth\EmailCodeLoginController;
use App\Http\Controllers\Auth\EmailCodeVerificationController;
use App\Http\Controllers\CompanyContractController;
use App\Http\Controllers\DashboardController;
use App\Http\Controllers\DocumentController;
use App\Http\Controllers\HandoverPhotoController;
use App\Http\Controllers\Payments\PaymentCancelController;
use App\Http\Controllers\Payments\PaymentProofController;
use App\Http\Controllers\Payments\PaymentQrCodeController;
use App\Http\Controllers\Payments\PaymentReturnController;
use App\Http\Controllers\Payments\PayMongoWebhookController;
use App\Http\Controllers\Payments\SimulatedCheckoutController;
use App\Http\Controllers\RentalContractController;
use App\Http\Controllers\VehicleController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public marketing site
|--------------------------------------------------------------------------
*/

Route::view('/', 'pages::marketing.home')->name('home');

Route::livewire('vehicles', 'pages::marketing.browse')->name('vehicles.index');
Route::livewire('compare', 'pages::marketing.compare')->name('vehicles.compare');
Route::get('vehicles/{vehicle:slug}', [VehicleController::class, 'show'])->name('vehicles.show');

Route::view('how-it-works', 'pages::marketing.how-it-works')->name('how-it-works');
Route::view('about', 'pages::marketing.about')->name('about');
Route::livewire('contact', 'pages::marketing.contact')->name('contact');
Route::view('faq', 'pages::marketing.faq')->name('faq');
Route::view('terms', 'pages::marketing.terms')->name('terms');

/*
|--------------------------------------------------------------------------
| Links from before rental companies replaced vehicle owners
|--------------------------------------------------------------------------
|
| Emails and bookmarks still point at the old owner URLs.
|
*/

Route::permanentRedirect('owner/{path?}', '/company/{path?}')->where('path', '.*');
Route::permanentRedirect('admin/owner-applications', '/admin/company-applications');

/*
|--------------------------------------------------------------------------
| Email codes (see config carhub.auth.email_codes)
|--------------------------------------------------------------------------
*/

Route::middleware(['guest', 'throttle:10,1'])->group(function () {
    Route::get('login/code', [EmailCodeLoginController::class, 'show'])->name('login.code');
    Route::post('login/code', [EmailCodeLoginController::class, 'store'])->name('login.code.store');
    Route::post('login/code/resend', [EmailCodeLoginController::class, 'resend'])->name('login.code.resend');
});

Route::middleware(['auth', 'throttle:10,1'])->group(function () {
    Route::post('email/verify-code', [EmailCodeVerificationController::class, 'store'])->name('verification.code');
    Route::post('email/verify-code/resend', [EmailCodeVerificationController::class, 'resend'])->name('verification.code.resend');
});

/*
|--------------------------------------------------------------------------
| Authenticated application
|--------------------------------------------------------------------------
*/

Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', DashboardController::class)->name('dashboard');
    Route::livewire('notifications', 'pages::notifications.index')->name('notifications.index');

    // Shared with administrators, who open these while reviewing.
    Route::get('documents/{document}', [DocumentController::class, 'show'])->name('documents.show');
    Route::get('documents/{document}/back', [DocumentController::class, 'back'])->name('documents.back');
    Route::get('company-contracts/{companyContract}', [CompanyContractController::class, 'show'])->name('company-contracts.show');
    Route::get('bookings/{booking}/contract', [RentalContractController::class, 'show'])->name('bookings.contract');
    Route::get('bookings/{booking}/handover-photos/{handoverPhoto}', [HandoverPhotoController::class, 'show'])->scopeBindings()->name('bookings.handover-photos.show');
    Route::livewire('bookings/{booking}/tracking', 'pages::tracking.show')->name('bookings.tracking');
    Route::get('payments/qr-code', PaymentQrCodeController::class)->name('payments.qr-code');
    Route::get('payments/{payment}/proof', PaymentProofController::class)->name('payments.proof');

    // Renter accounts: finding, booking, and taking trips, once two IDs are approved.
    Route::middleware(['role:renter', 'identity.verified'])->group(function () {
        Route::livewire('renter', 'pages::renter.dashboard')->name('renter.dashboard');
        Route::livewire('renter/payments', 'pages::renter.payments')->name('renter.payments');

        Route::livewire('trips', 'pages::trips.index')->name('trips.index');
        Route::livewire('trips/{booking}', 'pages::trips.show')->name('trips.show');
        Route::livewire('trips/{booking}/checkout', 'pages::trips.checkout')->name('trips.checkout');

        Route::get('payments/{payment}/return', PaymentReturnController::class)->name('payments.return');
        Route::get('payments/{payment}/cancel', PaymentCancelController::class)->name('payments.cancel');
        Route::get('payments/{payment}/simulated', [SimulatedCheckoutController::class, 'show'])->middleware('signed')->name('payments.simulated.show');
        Route::post('payments/{payment}/simulated', [SimulatedCheckoutController::class, 'complete'])->name('payments.simulated.complete');
    });

    // Rental company accounts: verification, then listing vehicles and handling bookings.
    Route::middleware('role:company')->group(function () {
        Route::livewire('company/apply', 'pages::company.apply')->name('company.apply');

        Route::middleware('can:list-vehicles')->group(function () {
            Route::livewire('company', 'pages::company.dashboard')->name('company.dashboard');
            Route::livewire('company/payouts', 'pages::company.payouts')->name('company.payouts');
            Route::livewire('company/history', 'pages::company.history')->name('company.history');
            Route::livewire('company/contract', 'pages::company.contract')->name('company.contract');

            Route::prefix('company/vehicles')->name('company.vehicles.')->group(function () {
                Route::livewire('/', 'pages::company.vehicles.index')->name('index');
                Route::livewire('create', 'pages::company.vehicles.form')->name('create');
                Route::livewire('{vehicle}/edit', 'pages::company.vehicles.form')->name('edit');
            });

            Route::prefix('company/trackers')->name('company.trackers.')->group(function () {
                Route::livewire('/', 'pages::company.trackers.index')->name('index');
                Route::livewire('{tracker}', 'pages::company.trackers.show')->name('show');
            });

            Route::prefix('company/bookings')->name('company.bookings.')->group(function () {
                Route::livewire('/', 'pages::company.bookings.index')->name('index');
                Route::livewire('{booking}', 'pages::company.bookings.show')->name('show');
            });
        });
    });
});

/*
|--------------------------------------------------------------------------
| Payment gateway webhooks (signature-verified, CSRF-exempt)
|--------------------------------------------------------------------------
*/

Route::post('webhooks/paymongo', PayMongoWebhookController::class)->name('webhooks.paymongo');

require __DIR__.'/settings.php';
require __DIR__.'/admin.php';
