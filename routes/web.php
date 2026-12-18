<?php

use App\Http\Controllers\Admin\DashboardController;
use App\Http\Controllers\Auth\AuthController;
use App\Http\Controllers\Auth\PasswordResetController;
use App\Http\Controllers\Coach\CoachController;
use App\Http\Controllers\StripePaymentController;
use App\Http\Controllers\StripeWebhookController;
use App\Http\Controllers\Coach\CoachScheduleSessionController;
use App\Http\Controllers\PageController;
use App\Http\Controllers\SessionRequestController;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Public website
|--------------------------------------------------------------------------
*/
Route::get('/', [PageController::class, 'home'])->name('home');
Route::get('/media/{path}', [\App\Http\Controllers\MediaController::class, 'show'])
    ->where('path', '.*')
    ->name('media.show');
Route::get('/download/{path}', [\App\Http\Controllers\MediaController::class, 'download'])
    ->where('path', '.*')
    ->name('media.download');
Route::get('/find-a-coach', [PageController::class, 'findACoach'])->name('find-a-coach');
Route::get('/training-near-you', [PageController::class, 'trainingNearYou'])->name('training-near-you');
Route::get('/become-a-coach', [PageController::class, 'becomeACoach'])->name('become-a-coach');
Route::post('/become-a-coach', [PageController::class, 'submitBecomeACoach'])->name('become-a-coach.submit');
Route::get('/about', [PageController::class, 'about'])->name('about');
Route::get('/faq', [PageController::class, 'faq'])->name('faq');
Route::get('/contact', [PageController::class, 'contact'])->name('contact');
Route::post('/contact', [PageController::class, 'submitContact'])->name('contact.submit');
Route::get('/coach-profile', fn () => redirect()->route('find-a-coach'));
// "Request a Session" became "Request a Coach"; links in older emails keep working.
Route::get('/request-session', fn (\Illuminate\Http\Request $request) => redirect(
    '/request-a-coach'.($request->getQueryString() ? '?'.$request->getQueryString() : ''),
    301
));
Route::get('/coaches/{coach}', [PageController::class, 'coachProfile'])->name('coach-profile');
Route::get('/requests/{reference}', [PageController::class, 'openSessionRequest'])->name('open-session-request');
Route::get('/s/{token}',[PageController::class, 'sharedGroupSession'])->name('group-session.share');
Route::get('/api/coaches/{coach}/slots', [\App\Http\Controllers\BookingController::class, 'slots'])->name('coaches.slots');
Route::get('/api/stripe/config', [StripePaymentController::class, 'config'])->name('stripe.config');
Route::post('/api/stripe/webhook', StripeWebhookController::class)->name('stripe.webhook');

Route::middleware('auth')->group(function () {
    // Limited per account so the fee checkout (off since Dec 2026) can't be used to test stolen cards.
    Route::post('/api/stripe/booking-intent', [StripePaymentController::class, 'createBookingIntent'])->middleware('throttle:12,1')->name('stripe.booking-intent');
    Route::post('/api/stripe/confirm-booking', [StripePaymentController::class, 'confirmBooking'])->name('stripe.confirm-booking');
    Route::post('/account/text-alerts', [\App\Http\Controllers\TextAlertController::class, 'update'])->middleware('throttle:10,1')->name('text-alerts.update');

    Route::middleware('role:athlete')->group(function () {
        Route::get('/player-dashboard', [PageController::class, 'playerDashboard'])->name('player-dashboard');
        Route::post('/account/request-alerts', [\App\Http\Controllers\RequestAlertController::class, 'update'])->middleware('throttle:10,1')->name('request-alerts.update');
        Route::get('/account/photo', [\App\Http\Controllers\AccountPhotoController::class, 'show'])->name('account.photo.show');
        Route::post('/account/photo', [\App\Http\Controllers\AccountPhotoController::class, 'update'])->middleware('throttle:10,1')->name('account.photo.update');
        Route::delete('/account/photo', [\App\Http\Controllers\AccountPhotoController::class, 'destroy'])->name('account.photo.destroy');
        Route::post('/membership/checkout', [\App\Http\Controllers\SubscriptionController::class, 'checkout'])->name('subscription.checkout');
        Route::get('/membership/return', [\App\Http\Controllers\SubscriptionController::class, 'returnFromCheckout'])->name('subscription.return');
        Route::post('/membership', [\App\Http\Controllers\SubscriptionController::class, 'update'])->name('subscription.update');
        Route::get('/book/{coach}', [PageController::class, 'bookCoach'])->name('book-coach');
        Route::get('/request-a-coach', [PageController::class, 'requestSession'])->name('request-session');
        Route::post('/api/session-requests', [SessionRequestController::class, 'store'])->name('session-requests.store');
        Route::post('/api/session-requests/{reference}/join', [SessionRequestController::class, 'join'])->name('session-requests.join');
        Route::post('/api/session-requests/{reference}/cancel', [SessionRequestController::class, 'cancel'])->name('session-requests.cancel');
        Route::post('/api/session-requests/{reference}/leave', [SessionRequestController::class, 'leave'])->name('session-requests.leave');
        Route::post('/api/bookings', [\App\Http\Controllers\BookingController::class, 'store'])->name('bookings.store');
        Route::post('/api/bookings/multi', [\App\Http\Controllers\BookingController::class, 'storeMultiple'])->name('bookings.store-multiple');
        Route::post('/api/bookings/{reference}/cancel', [\App\Http\Controllers\BookingController::class, 'cancel'])->name('bookings.cancel');
        Route::post('/api/group-sessions/{group}/join', [\App\Http\Controllers\BookingController::class, 'requestJoin'])->name('group-sessions.join');
    });

    Route::get('/api/session-requests', [SessionRequestController::class, 'index'])->name('session-requests.index');
    Route::get('/api/session-requests/{reference}', [SessionRequestController::class, 'show'])->name('session-requests.show');

    Route::middleware('role:coach')->group(function () {
        Route::post('/api/session-requests/{reference}/accept', [SessionRequestController::class, 'accept'])->name('session-requests.accept');
        Route::post('/api/session-requests/{reference}/decline', [SessionRequestController::class, 'decline'])->name('session-requests.decline');
        Route::patch('/api/session-requests/{reference}', [SessionRequestController::class, 'update'])->name('session-requests.update');
        Route::post('/api/session-requests/{reference}/players/{player}/confirm', [SessionRequestController::class, 'confirmPlayer'])->whereNumber('player')->name('session-requests.players.confirm');
        Route::post('/api/session-requests/{reference}/players/{player}/decline', [SessionRequestController::class, 'declinePlayer'])->whereNumber('player')->name('session-requests.players.decline');
    });
});

/*
|--------------------------------------------------------------------------
| Auth
|--------------------------------------------------------------------------
*/
Route::middleware('guest')->group(function () {
    Route::get('/login', [AuthController::class, 'showLogin'])->name('login');
    Route::post('/login', [AuthController::class, 'login'])->name('login.attempt');
    Route::get('/register', [AuthController::class, 'showRegister'])->name('register');
    Route::post('/register', [AuthController::class, 'register'])->name('register.store');
});

// Also open while signed in, so a reset link works on a device that's still logged in.
Route::get('/forgot-password', [PasswordResetController::class, 'showForgot'])->name('password.request');
Route::post('/forgot-password', [PasswordResetController::class, 'sendLink'])->name('password.email');
Route::get('/reset-password/{token}', [PasswordResetController::class, 'showReset'])->name('password.reset');
Route::post('/reset-password', [PasswordResetController::class, 'reset'])->name('password.update');

Route::post('/logout', [AuthController::class, 'logout'])->middleware('auth')->name('logout');

/*
|--------------------------------------------------------------------------
| Coach portal
|--------------------------------------------------------------------------
*/
Route::prefix('coach')->name('coach.')->middleware(['auth', 'role:coach'])->group(function () {
    Route::get('/schedule', [CoachController::class, 'schedule'])->name('schedule');
    Route::post('/schedule/availability', [CoachController::class, 'storeAvailability'])->name('schedule.availability.store');
    Route::patch('/schedule/availability/{slot}', [CoachController::class, 'updateAvailability'])->name('schedule.availability.update');
    Route::delete('/schedule/availability/{slot}', [CoachController::class, 'destroyAvailability'])->name('schedule.availability.destroy');
    Route::post('/schedule/sessions', [CoachScheduleSessionController::class, 'store'])->name('schedule.sessions.store');
    Route::get('/schedule/sessions/{booking}', [CoachScheduleSessionController::class, 'show'])->name('schedule.sessions.show');
    Route::patch('/schedule/sessions/{booking}', [CoachScheduleSessionController::class, 'update'])->name('schedule.sessions.update');
    Route::patch('/schedule/sessions/{booking}/move', [CoachScheduleSessionController::class, 'move'])->name('schedule.sessions.move');
    Route::delete('/schedule/sessions/{booking}', [CoachScheduleSessionController::class, 'destroy'])->name('schedule.sessions.destroy');
    Route::post('/schedule/joins/{join}/accept', [CoachScheduleSessionController::class, 'acceptJoin'])->name('schedule.joins.accept');
    Route::post('/schedule/joins/{join}/decline', [CoachScheduleSessionController::class, 'declineJoin'])->name('schedule.joins.decline');
    Route::post('/schedule/series/{series}/cancel', [CoachScheduleSessionController::class, 'cancelSeries'])->name('schedule.series.cancel');
    Route::patch('/group-sessions/{group}/visibility', [CoachScheduleSessionController::class, 'visibility'])->name('group-sessions.visibility');
    Route::post('/schedule/blocks', [CoachController::class, 'storeTimeBlock'])->name('schedule.blocks.store');
    Route::delete('/schedule/blocks/{block}', [CoachController::class, 'destroyTimeBlock'])->name('schedule.blocks.destroy');
    Route::get('/dashboard', [CoachController::class, 'dashboard'])->name('dashboard');
    Route::post('/plan/checkout', [\App\Http\Controllers\Coach\CoachPlanController::class, 'checkout'])->name('plan.checkout');
    Route::get('/plan/return', [\App\Http\Controllers\Coach\CoachPlanController::class, 'returnFromCheckout'])->name('plan.return');
    Route::post('/plan/change', [\App\Http\Controllers\Coach\CoachPlanController::class, 'change'])->name('plan.change');
    Route::post('/plan', [\App\Http\Controllers\Coach\CoachPlanController::class, 'update'])->name('plan.update');
    Route::get('/profile', [CoachController::class, 'profile'])->name('profile');
    Route::get('/api/status', [CoachController::class, 'status'])->name('status');
    Route::put('/profile', [CoachController::class, 'updateProfile'])->name('profile.update');
    Route::get('/player-overview', [CoachController::class, 'playerOverview'])->name('player-overview');
    Route::get('/players/{player}', [CoachController::class, 'playerShow'])->name('players.show');
    Route::post('/players/{player}/videos', [CoachController::class, 'storeVideo'])->name('players.videos.store');
    Route::delete('/players/{player}/videos/{video}', [CoachController::class, 'destroyVideo'])->name('players.videos.destroy');
    Route::get('/add-report', [CoachController::class, 'addReport'])->name('add-report');
    Route::post('/add-report/generate', [CoachController::class, 'generateReport'])->name('add-report.generate');
    Route::post('/add-report', [CoachController::class, 'storeReport'])->name('add-report.store');
    Route::get('/reports/{report}/edit', [CoachController::class, 'editReport'])->name('reports.edit');
    Route::put('/reports/{report}', [CoachController::class, 'updateReport'])->name('reports.update');
    Route::post('/players/{player}/notes', [CoachController::class, 'storeNote'])->name('players.notes.store');
    Route::put('/players/{player}/notes/{note}', [CoachController::class, 'updateNote'])->name('players.notes.update');
    Route::delete('/players/{player}/notes/{note}', [CoachController::class, 'destroyNote'])->name('players.notes.destroy');
});

/*
|--------------------------------------------------------------------------
| Admin dashboard
|--------------------------------------------------------------------------
*/
Route::prefix('admin')->name('admin.')->middleware(['auth', 'role:admin'])->group(function () {
    Route::get('/', [DashboardController::class, 'index'])->name('dashboard');
    Route::get('/schedule', [DashboardController::class, 'schedule'])->name('schedule');
    Route::get('/coaches', [DashboardController::class, 'coaches'])->name('coaches');
    Route::post('/coaches', [DashboardController::class, 'storeCoach'])->name('coaches.store');
    Route::patch('/coaches/{coach}', [DashboardController::class, 'updateCoach'])->name('coaches.update');
    Route::patch('/coaches/{coach}/status', [DashboardController::class, 'updateCoachStatus'])->name('coaches.status');
    Route::patch('/coaches/{coach}/approval', [DashboardController::class, 'updateCoachApproval'])->name('coaches.approval');
    Route::patch('/coaches/{coach}/founding', [DashboardController::class, 'updateCoachFounding'])->name('coaches.founding');
    Route::post('/coaches/{coach}/complimentary', [DashboardController::class, 'coachComplimentaryMembership'])->name('coaches.complimentary');
    Route::delete('/coaches/{coach}', [DashboardController::class, 'destroyCoach'])->name('coaches.destroy');
    Route::get('/bookings', [DashboardController::class, 'bookings'])->name('bookings');
    Route::get('/locations', [DashboardController::class, 'locations'])->name('locations');
    Route::post('/locations', [DashboardController::class, 'storeLocation'])->name('locations.store');
    Route::delete('/locations/{location}', [DashboardController::class, 'destroyLocation'])->name('locations.destroy');
    Route::post('/towns', [DashboardController::class, 'storeTown'])->name('towns.store');
    Route::delete('/towns/{town}', [DashboardController::class, 'destroyTown'])->name('towns.destroy');
    Route::get('/athletes', [DashboardController::class, 'athletes'])->name('athletes');
    Route::delete('/athletes/{athlete}', [DashboardController::class, 'destroyAthlete'])->name('athletes.destroy');
    Route::post('/athletes/{athlete}/complimentary', [DashboardController::class, 'complimentaryMembership'])->name('athletes.complimentary');
    Route::get('/messages', [DashboardController::class, 'messages'])->name('messages');
    Route::get('/texts', [DashboardController::class, 'texts'])->name('texts');
    Route::patch('/messages/{message}/read', [DashboardController::class, 'markMessageRead'])->name('messages.read');
});
