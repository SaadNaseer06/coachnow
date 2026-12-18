<?php

namespace App\Services;

use App\Mail\BookingCancelledMail;
use App\Mail\BookingConfirmedMail;
use App\Mail\CoachNewBookingMail;
use App\Mail\CoachPendingReviewMail;
use App\Mail\CoachStatusChangedMail;
use App\Mail\ContactMessageMail;
use App\Mail\MembershipConfirmedMail;
use App\Mail\NewSignupMail;
use App\Mail\PasswordResetMail;
use App\Mail\RequestedSessionAlertMail;
use App\Mail\SessionRequestAcceptedMail;
use App\Mail\SessionRequestConfirmationMail;
use App\Mail\SessionRequestForCoachMail;
use App\Mail\SessionRequestJoinMail;
use App\Mail\SessionRequestPlaceMail;
use App\Mail\SeriesCancelledMail;
use App\Mail\SessionRescheduledMail;
use App\Mail\WelcomeUserMail;
use App\Models\Booking;
use App\Models\Coach;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\SessionRequestPlayer;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Throwable;

/**
 * Every CoachNear email goes through here. Booking emails also trigger the matching text
 * (TextAlerts decides who gets one: opted-in Family members, and coaches if switched on).
 */
class AppMailer
{
    public function __construct(private TextAlerts $texts) {}

    public function sendWelcome(User $user): void
    {
        $this->deliver($user->email, new WelcomeUserMail($user));
    }

    public function sendPasswordReset(User $user, string $token): void
    {
        $this->deliver($user->email, new PasswordResetMail($user, $token));
    }

    /** Lee, Dec 15: tell the owner about every new player and coach sign-up. */
    public function notifyNewSignup(User $user): void
    {
        $addresses = self::signupAlertAddresses()
            ->reject(fn ($address) => strcasecmp($address, (string) $user->email) === 0);

        foreach ($addresses as $address) {
            $this->deliver($address, new NewSignupMail($user));
        }
    }

    /** Who gets the new sign-up email (empty when it's switched off). */
    public static function signupAlertAddresses(): \Illuminate\Support\Collection
    {
        $setting = trim((string) config('coachnow.signup_alert_emails'));
        if ($setting === '' || strtolower($setting) === 'off') {
            return collect();
        }

        return collect(explode(',', $setting))
            ->map(fn ($address) => trim($address))
            ->filter(fn ($address) => filter_var($address, FILTER_VALIDATE_EMAIL))
            ->unique(fn ($address) => strtolower($address))
            ->values();
    }

    /**
     * A new coach registered. The admin hears about it here only when the coach needs approving,
     * or when no one gets the new sign-up email; otherwise that email already covers it.
     */
    public function notifyAdminsOfPendingCoach(Coach $coach): void
    {
        $coach->loadMissing('user');
        $admin = (string) config('coachnow.admin_email');

        if ($admin === '' || (! Coach::approvalRequired() && self::signupAlertAddresses()->isNotEmpty())) {
            return;
        }

        $this->deliver($admin, new CoachPendingReviewMail($coach));
    }

    /**
     * A coach went live on their own (no approval step): tell the admin, and confirm to the coach.
     */
    public function notifyCoachWentLive(Coach $coach): void
    {
        $coach->loadMissing('user');
        $admin = (string) config('coachnow.admin_email');

        if ($admin !== '') {
            $this->deliver($admin, new CoachPendingReviewMail($coach, live: true));
        }

        $this->notifyCoachStatusChanged($coach, 'active');
    }

    public function notifyCoachStatusChanged(Coach $coach, string $status): void
    {
        $coach->loadMissing('user');
        $email = $coach->user?->email;

        if (! $email) {
            return;
        }

        $this->deliver($email, new CoachStatusChangedMail($coach, $status));
    }

    public function sendSessionRequestConfirmation(SessionRequest $session): void
    {
        $session->loadMissing('requester');
        $email = $session->requester?->email;

        if (! $email) {
            return;
        }

        $this->deliver($email, new SessionRequestConfirmationMail($session));
    }

    /** Every family on the session, so anyone who asked to join early can arrange payment too. */
    /**
     * Tell coaches about a new session request straight away: by email, and by text for
     * coaches who turned texts on. Returns how many coaches were told.
     */
    public function notifyCoachesOfNewRequest(SessionRequest $session): int
    {
        $coaches = $session->coachesToAlert();
        $townName = $session->isTargeted() ? null : $session->areaTown()?->name;

        foreach ($coaches as $coach) {
            $this->deliver($coach->user->email, new SessionRequestForCoachMail($session, $coach, $townName));
            $this->quietly(fn () => $this->texts->newRequestForCoach($session, $coach->user));
        }

        return $coaches->count();
    }

    /**
     * Member benefit: members who chose this area hear about a new requested group session by
     * email, and by text if they turned texts on. Not the family who asked, nor anyone already
     * on it. Returns how many members were told.
     */
    public function notifyMembersOfNewRequest(SessionRequest $session): int
    {
        $town = $session->areaTown();
        if (! $town) {
            return 0;
        }

        $session->loadMissing('players');
        $onIt = $session->players->pluck('user_id')->push($session->requester_id)->filter()->map(fn ($id) => (int) $id)->all();

        $members = User::query()
            ->where('role', 'athlete')
            ->where('preferred_town_id', $town->id)
            ->where('request_alerts', true)
            ->whereNotIn('id', $onIt)
            ->get()
            ->filter(fn (User $user) => filled($user->email) && $user->getsRequestedSessionAlerts());

        foreach ($members as $member) {
            $this->deliver($member->email, new RequestedSessionAlertMail($session, $member, $town->name));
            $this->quietly(fn () => $this->texts->newRequestedSession($session, $member));
        }

        return $members->count();
    }

    public function sendSessionRequestAccepted(SessionRequest $session): void
    {
        $session->loadMissing(['requester', 'hostCoach.user', 'players.user']);

        $session->players
            ->filter(fn (SessionRequestPlayer $player) => $player->isActive())
            ->map(fn (SessionRequestPlayer $player) => $player->user)
            ->push($session->requester)
            ->filter(fn (?User $user) => $user?->email)
            ->unique('email')
            ->each(function (User $user) use ($session) {
                $this->deliver($user->email, new SessionRequestAcceptedMail($session));
                $this->quietly(fn () => $this->texts->sessionRequestAccepted($session, $user));
            });
    }

    public function sendJoinRequestToCoach(SessionRequest $session, ?SessionRequestPlayer $player): void
    {
        $session->loadMissing('hostCoach.user');
        $email = $session->hostCoach?->user?->email;

        if (! $email || ! $player) {
            return;
        }

        $player->loadMissing('user');
        $this->deliver($email, new SessionRequestJoinMail($session, $player));
    }

    public function sendPlaceUpdate(SessionRequest $session, SessionRequestPlayer $player, bool $confirmed): void
    {
        $player->loadMissing('user');
        $email = $player->user?->email;

        if (! $email) {
            return;
        }

        $session->loadMissing('hostCoach.user');
        $this->deliver($email, new SessionRequestPlaceMail($session, $confirmed));

        if ($confirmed) {
            $this->quietly(fn () => $this->texts->placeConfirmed($session, $player->user));
        }
    }

    public function sendMembershipConfirmed(User $user): void
    {
        $this->deliver($user->email, new MembershipConfirmedMail($user));
    }

    public function sendCoachTrialEnding(Coach $coach): void
    {
        $this->deliver((string) $coach->user?->email, new \App\Mail\CoachTrialEndingMail($coach));
    }

    /**
     * Parent receipt + coach alert for one checkout.
     *
     * @param  list<Booking>  $bookings
     * @param  'single'|'private_group'|'group_join'  $kind
     */
    public function notifyBookingCreated(array $bookings, string $kind, User $parent): void
    {
        if ($bookings === []) {
            return;
        }

        foreach ($bookings as $booking) {
            $booking->loadMissing(['coach.user', 'athlete', 'location', 'groupSession']);
        }

        $this->deliver($parent->email, new BookingConfirmedMail($bookings, $kind));

        $coachEmail = $bookings[0]->coach?->user?->email;
        if ($coachEmail) {
            $this->deliver($coachEmail, new CoachNewBookingMail($bookings, $kind, $parent->name));
        }

        $this->quietly(fn () => $this->texts->bookingCreated($bookings, $kind, $parent));
    }

    /**
     * One email per parent account on the moved session (a group can span several families).
     *
     * @return int Number of parents emailed.
     */
    public function notifySessionRescheduled(Booking $booking, string $oldDate, string $oldTime, ?Location $oldLocation = null): int
    {
        $booking->loadMissing(['coach', 'location', 'groupSession']);

        $roster = $booking->group_session_id
            ? Booking::query()->with('athlete')->where('group_session_id', $booking->group_session_id)->where('status', '!=', 'cancelled')->get()
            : collect([$booking->loadMissing('athlete')]);

        $sent = 0;
        foreach ($roster->filter(fn (Booking $b) => $b->athlete?->email)->groupBy('athlete_id') as $family) {
            $first = $family->first();
            $playerNames = $family
                ->map(fn (Booking $b) => $b->displayName())
                ->filter()
                ->unique()
                ->values()
                ->all();
            $this->deliver($first->athlete->email, new SessionRescheduledMail(
                $booking,
                $playerNames !== [] ? $playerNames : ['your player'],
                $oldDate,
                $oldTime,
                $oldLocation,
            ));
            $this->quietly(fn () => $this->texts->sessionRescheduled($family->values(), $oldDate, $oldTime));
            $sent++;
        }

        return $sent;
    }

    /**
     * @param  list<Booking>  $cancelled
     */
    public function notifySeriesCancelled(array $cancelled, float $refund): void
    {
        if ($cancelled === []) {
            return;
        }

        $cancelled[0]->loadMissing(['coach', 'athlete']);
        if ($cancelled[0]->athlete?->email) {
            $this->deliver($cancelled[0]->athlete->email, new SeriesCancelledMail($cancelled, $refund));
            $this->quietly(fn () => $this->texts->seriesCancelled($cancelled));
        }
    }

    /** The parent cancelled. */
    public function notifyBookingCancelled(Booking $booking): void
    {
        $booking->loadMissing(['coach.user', 'athlete', 'location', 'groupSession']);

        if ($booking->athlete?->email) {
            $this->deliver($booking->athlete->email, new BookingCancelledMail($booking, 'parent'));
        }

        if ($booking->coach?->user?->email) {
            $this->deliver($booking->coach->user->email, new BookingCancelledMail($booking, 'coach'));
        }

        $this->quietly(fn () => $this->texts->bookingCancelled($booking));
    }

    /**
     * The coach cancelled a session: one email per family, for sessions that haven't happened yet.
     *
     * @param  list<Booking>  $cancelled
     * @param  array<int, float>  $refunds  CoachNear fee refunded, by booking id.
     */
    public function notifyCoachCancelled(array $cancelled, array $refunds): void
    {
        collect($cancelled)
            ->filter(fn (Booking $b) => $b->athlete_id && ! ($b->startsAt()?->isPast() ?? true))
            ->groupBy('athlete_id')
            ->each(function ($family) use ($refunds) {
                $first = $family->first()->loadMissing(['coach.user', 'athlete', 'location', 'groupSession']);
                if ($first->athlete?->email) {
                    $names = $family->map(fn (Booking $b) => $b->displayName())->unique()->implode(', ');
                    $this->deliver($first->athlete->email, new BookingCancelledMail($first, 'coach_cancelled', (float) $family->sum(fn (Booking $b) => $refunds[$b->id] ?? 0), $names));
                    $this->quietly(fn () => $this->texts->coachCancelled($family->values()));
                }
            });
    }

    /**
     * @param  array{name:string,email:string,topic:string,message:string}  $payload
     */
    public function sendContactMessage(array $payload): void
    {
        $admin = (string) config('coachnow.admin_email');

        if ($admin === '') {
            return;
        }

        $this->deliver($admin, new ContactMessageMail($payload));
    }

    /** A text problem must never stop the email or the booking itself. */
    private function quietly(callable $send): void
    {
        try {
            $send();
        } catch (Throwable $e) {
            Log::warning('Text alert failed: '.$e->getMessage(), ['exception' => $e::class]);
        }
    }

    private function deliver(string $email, object $mailable): void
    {
        try {
            Mail::to($email)->send($mailable);
        } catch (Throwable $e) {
            $this->logFailure($e, $email, $mailable::class);
        }
    }

    private function logFailure(Throwable $e, string $email = '', string $mailable = ''): void
    {
        $message = $e->getMessage();

        if (str_contains($message, 'only send testing emails') || str_contains($message, 'verify a domain')) {
            $message .= ' | Fix: verify a domain at https://resend.com/domains, then set MAIL_FROM_ADDRESS to an address on that domain (not onboarding@resend.dev).';
        }

        Log::warning('Mail send failed: '.$message, [
            'exception' => $e::class,
            'to' => $email,
            'mailable' => $mailable,
            'mailer' => config('mail.default'),
            'from' => config('mail.from.address'),
        ]);
    }
}