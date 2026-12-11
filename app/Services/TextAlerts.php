<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\SessionRequest;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Text versions of the booking emails, for people who want them: parents with an active
 * Family membership who opted in (and coaches, if COACHNOW_SMS_COACHES is on). Everyone
 * else keeps getting email only. AppMailer calls these next to the matching email.
 */
class TextAlerts
{
    public const OPT_IN_LINE = 'Msg & data rates may apply. Reply HELP for help, STOP to opt out.';

    public function __construct(private SmsSender $sms) {}

    /** Sent once when someone turns texts on: the consent confirmation carriers expect. */
    public function welcome(User $user): void
    {
        $this->text($user, 'CoachNear: Text alerts are on for your bookings, 24-hour reminders, cancellations and changes. '.self::OPT_IN_LINE, 'opt_in');
    }

    /**
     * @param  list<Booking>  $bookings
     * @param  'single'|'private_group'|'group_join'  $kind
     */
    public function bookingCreated(array $bookings, string $kind, User $parent): void
    {
        $first = $bookings[0] ?? null;
        if (! $first) {
            return;
        }

        $coach = $first->coach?->display_name ?? 'your coach';
        $players = $this->names(collect($bookings));
        $sessions = collect($bookings)->unique(fn (Booking $b) => $b->session_date?->toDateString().' '.$b->session_time)->count();

        $this->text($parent, $sessions > 1
            ? "CoachNear: Booked! {$sessions} sessions for {$players} with {$coach}, starting {$this->when($first)}.{$this->where($first)}"
            : "CoachNear: Booked! {$players} with {$coach}, {$this->when($first)}.{$this->where($first)} Ref {$first->reference}.",
            'booking_confirmed');

        $coachUser = $first->coach?->user;
        if ($coachUser) {
            $what = $sessions > 1 ? "{$sessions} sessions starting {$this->when($first)}" : $this->when($first);
            $this->text($coachUser, "CoachNear: New booking - {$players} ({$parent->name}), {$what}.{$this->where($first)}", 'coach_new_booking');
        }
    }

    /** The parent cancelled: a copy for them and a heads-up for the coach. */
    public function bookingCancelled(Booking $booking): void
    {
        $player = $booking->displayName();
        $coach = $booking->coach?->display_name ?? 'your coach';

        if ($booking->athlete) {
            $this->text($booking->athlete, "CoachNear: You cancelled {$player}'s session with {$coach} on {$this->when($booking)}.", 'booking_cancelled');
        }

        if ($booking->coach?->user) {
            $parent = $booking->athlete?->name ? " ({$booking->athlete->name})" : '';
            $this->text($booking->coach->user, "CoachNear: {$player}{$parent} cancelled the session on {$this->when($booking)}.", 'coach_booking_cancelled');
        }
    }

    /**
     * The coach cancelled: one text per family.
     *
     * @param  Collection<int, Booking>  $family
     */
    public function coachCancelled(Collection $family): void
    {
        $first = $family->first();
        if (! $first?->athlete) {
            return;
        }

        $coach = $first->coach?->display_name ?? 'Your coach';
        $this->text($first->athlete, "CoachNear: {$coach} cancelled {$this->names($family)}'s session on {$this->when($first)}. Check your email for details.", 'coach_cancelled');
    }

    /** @param  list<Booking>  $cancelled */
    public function seriesCancelled(array $cancelled): void
    {
        $first = $cancelled[0] ?? null;
        if (! $first?->athlete) {
            return;
        }

        $count = count($cancelled);
        $coach = $first->coach?->display_name ?? 'Your coach';
        $sessions = $count === 1 ? 'weekly session' : "{$count} weekly sessions";
        $this->text($first->athlete, "CoachNear: {$coach} cancelled {$this->names(collect($cancelled))}'s {$sessions}, starting {$this->when($first)}. Check your email for details.", 'series_cancelled');
    }

    /**
     * @param  Collection<int, Booking>  $family  This parent's bookings on the moved session.
     */
    public function sessionRescheduled(Collection $family, string $oldDate, ?string $oldTime): void
    {
        $first = $family->first();
        if (! $first?->athlete) {
            return;
        }

        $coach = $first->coach?->display_name ?? 'Your coach';
        $players = $this->names($family);
        $timeChanged = $oldDate !== $first->session_date?->toDateString()
            || substr((string) $oldTime, 0, 5) !== substr((string) $first->session_time, 0, 5);

        $body = $timeChanged
            ? "CoachNear: {$coach} moved {$players}'s session from {$this->whenOf($oldDate, $oldTime)} to {$this->when($first)}.{$this->where($first)}"
            : "CoachNear: New location for {$players}'s session on {$this->when($first)}:".($this->where($first) ?: ' to be confirmed by your coach.');

        $this->text($first->athlete, $body, 'session_rescheduled');
    }

    /** A new session request a coach can take (only sent if coach texts are switched on). */
    public function newRequestForCoach(SessionRequest $session, User $coach): void
    {
        $sport = filled($session->sport) ? $session->sport.' ' : '';
        $where = \App\Mail\SessionRequestForCoachMail::locationLabel($session);
        $link = \App\Mail\SessionRequestForCoachMail::acceptUrl($session);

        $this->text($coach, "CoachNear: New {$sport}coach request - {$session->session_type}, {$session->whenLabel()} at {$where}. View & accept: {$link}", 'coach_new_request');
    }

    /** A coach took on a session request: the families on it hear straight away. */
    public function sessionRequestAccepted(SessionRequest $session, User $parent): void
    {
        $coach = $session->hostCoach?->display_name ?? 'A coach';
        $where = $session->location?->name ?? $session->location_name;
        $this->text($parent, "CoachNear: {$coach} accepted request {$session->reference}: {$session->whenLabel()}".($where ? " at {$where}" : '').'. Check your email to arrange payment.', 'request_accepted');
    }

    /** A member hears first about a new requested group session in their area. */
    public function newRequestedSession(SessionRequest $session, User $member): void
    {
        $sport = filled($session->sport) ? $session->sport.' ' : '';
        $area = $session->areaTown()?->name ?? $session->location_city;
        $link = route('open-session-request', $session->reference, absolute: true);

        $this->text($member, "CoachNear: New requested {$sport}group session".($area ? " in {$area}" : '')." - {$session->whenLabel()}. View & join: {$link}", 'requested_session_alert');
    }

    public function placeConfirmed(SessionRequest $session, User $parent): void
    {
        $coach = $session->hostCoach?->display_name ?? 'Your coach';
        $this->text($parent, "CoachNear: {$coach} confirmed your place on {$session->whenLabel()}.".($session->location_name ? " {$session->location_name}." : ''), 'place_confirmed');
    }

    /**
     * Reminders for sessions starting within the next 24 hours. Each booking is handled once;
     * bookings made inside that window are skipped, since the confirmation just went out.
     *
     * @return int Texts sent (or recorded, in test mode).
     */
    public function sendReminders(?Carbon $now = null): int
    {
        $now ??= now();
        $hours = max(1, (int) config('coachnow.sms.reminder_hours', 24));
        $until = $now->copy()->addHours($hours);

        $due = Booking::query()
            ->where('status', 'confirmed')
            ->whereNull('reminder_texted_at')
            ->whereNotNull('session_time')
            ->whereDate('session_date', '>=', $now->toDateString())
            ->whereDate('session_date', '<=', $until->toDateString())
            ->with(['coach.user', 'athlete', 'location'])
            ->get()
            ->filter(fn (Booking $b) => ($start = $b->startsAt()) && $start->gt($now) && $start->lte($until));

        $sent = 0;
        foreach ($due->groupBy(fn (Booking $b) => $b->coach_id.'|'.$b->session_date->toDateString().'|'.substr((string) $b->session_time, 0, 5)) as $slot) {
            $first = $slot->first();
            $start = $first->startsAt();
            $bookedAhead = fn (Booking $b) => $b->created_at === null || $b->created_at->lte($start->copy()->subHours($hours));

            foreach ($slot->filter($bookedAhead)->groupBy('athlete_id') as $family) {
                $parent = $family->first()->athlete;
                if ($parent && $this->text($parent, "CoachNear reminder: {$this->names($family)} has a session with {$first->coach?->display_name} {$this->relativeWhen($first, $now)}.{$this->where($first)}", 'reminder')) {
                    $sent++;
                }
            }

            // The coach hears once per session, even if more families join after the run.
            $coachUser = $first->coach?->user;
            $alreadyReminded = Booking::query()
                ->where('coach_id', $first->coach_id)
                ->whereDate('session_date', $first->session_date->toDateString())
                ->where('session_time', $first->session_time)
                ->whereNotNull('reminder_texted_at')
                ->exists();
            if ($coachUser && ! $alreadyReminded && $slot->contains($bookedAhead)
                && $this->text($coachUser, "CoachNear reminder: session {$this->relativeWhen($first, $now)} with {$this->names($slot)}.{$this->where($first)}", 'coach_reminder')) {
                $sent++;
            }

            Booking::query()->whereKey($slot->modelKeys())->update(['reminder_texted_at' => $now]);
        }

        return $sent;
    }

    private function text(User $user, string $body, string $kind): bool
    {
        if (! $user->wantsTexts()) {
            return false;
        }

        $this->sms->send($user, $user->smsNumber(), $body, $kind);

        return true;
    }

    /** @param  Collection<int, Booking>  $bookings */
    private function names(Collection $bookings): string
    {
        $names = $bookings->map(fn (Booking $b) => $b->displayName())->filter()->unique()->values();

        return match ($names->count()) {
            0 => 'your player',
            1 => $names[0],
            default => $names->slice(0, -1)->implode(', ').' & '.$names->last(),
        };
    }

    private function when(Booking $booking): string
    {
        return $this->whenOf($booking->session_date?->toDateString(), $booking->session_time);
    }

    private function whenOf(?string $date, ?string $time): string
    {
        $day = $date ? Carbon::parse($date)->format('D M j') : 'a date to be set';

        return $time ? $day.' at '.Carbon::parse($time)->format('g:i A') : $day;
    }

    /** "tomorrow at 4:00 PM" / "today at 9:00 AM", with the date when it's further out. */
    private function relativeWhen(Booking $booking, Carbon $now): string
    {
        $date = $booking->session_date;
        $time = Carbon::parse($booking->session_time)->format('g:i A');

        return match (true) {
            $date->isSameDay($now) => "today at {$time}",
            $date->isSameDay($now->copy()->addDay()) => "tomorrow ({$date->format('D M j')}) at {$time}",
            default => "{$date->format('D M j')} at {$time}",
        };
    }

    private function where(Booking $booking): string
    {
        $name = $booking->location?->name;

        return $name ? " {$name}." : '';
    }
}
