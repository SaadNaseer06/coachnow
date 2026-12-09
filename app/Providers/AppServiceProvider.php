<?php

namespace App\Providers;

use App\Models\ContactMessage;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\User;
use Illuminate\Auth\Events\Login;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        //
    }

    public function boot(): void
    {
        Broadcast::routes(['middleware' => ['web', 'auth']]);

        // Last sign-in, so the admin can spot inactive accounts. Doesn't count as an edit to the account.
        Event::listen(Login::class, function (Login $event) {
            if ($event->user instanceof User) {
                User::query()->whereKey($event->user->getKey())->toBase()->update(['last_login_at' => now()]);
            }
        });

        Event::listen(MessageSending::class, function (MessageSending $event) {
            $logo = public_path('assets/logo.png');

            if (! is_file($logo)) {
                return;
            }

            $event->message->embedFromPath($logo, 'coachnow-logo', 'image/png');
        });

        View::composer(['layouts.coach', 'layouts.admin'], function ($view) {
            $user = auth()->user();
            $coach = $user?->coach;
            $isAdmin = (bool) $user?->isAdmin();
            SessionRequest::expireStale();

            $query = SessionRequest::query()
                ->with(['players.user', 'requester', 'hostCoach.user', 'requestedCoach.user', 'invitedCoaches', 'location', 'town'])
                ->whereIn('status', ['open', 'hosted', 'awaiting_deposit', 'confirmed'])
                ->orderByDesc('created_at');

            if ($isAdmin) {
                // Admins can view every request, including private/targeted ones.
            } elseif ($coach) {
                $query->visibleToCoach($coach)->current();
            } else {
                $query->whereRaw('1 = 0');
            }

            $sessionRequests = $query
                ->limit(40)
                ->get()
                ->map(fn (SessionRequest $session) => $session->toCoachPortalArray($isAdmin ? null : $coach))
                ->values()
                ->all();

            $view->with([
                'sessionRequests' => $sessionRequests,
                'coachPaymentNote' => $coach?->payment_instructions,
                'coachNeedsPhone' => $coach !== null && ! $isAdmin && blank($user?->phone),
                // Fields a coach can pick when accepting: their own venues and primary park first.
                'coachAcceptLocations' => $coach && ! $isAdmin
                    ? Location::query()->usableBy($coach)
                        ->orderByRaw('CASE WHEN coach_id = ? THEN 0 WHEN id = ? THEN 1 ELSE 2 END', [$coach->id, (int) $coach->location_id])
                        ->orderBy('name')
                        ->get()
                    : collect(),
                'currentCoachId' => $coach?->id,
                'currentCoachStatus' => $coach?->status,
                'sessionRequestsIsAdmin' => $isAdmin,
                'unreadContactCount' => $isAdmin
                    ? ContactMessage::query()->whereNull('read_at')->count()
                    : 0,
            ]);
        });

        if (! $this->app->environment('local')) {
            $rootUrl = rtrim((string) config('app.url'), '/');

            if ($rootUrl !== '') {
                \Illuminate\Support\Facades\URL::forceRootUrl($rootUrl);

                if (str_starts_with($rootUrl, 'https://')) {
                    \Illuminate\Support\Facades\URL::forceScheme('https');
                }
            }
        }
    }
}
