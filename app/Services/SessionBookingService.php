<?php

namespace App\Services;

use App\Models\Booking;
use App\Models\Coach;
use App\Models\CoachGroupSession;
use App\Models\CoachTimeBlock;
use App\Models\GroupJoinRequest;
use App\Models\SessionRequest;
use App\Models\SessionRequestPlayer;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class SessionBookingService
{
    public static function groupMembersOnlyMessage(): string
    {
        return 'Open Group Sessions are for Family members. Become a member for $'
            .number_format((float) config('coachnow.subscription.price', 10), 0).' per month to book.';
    }

    /**
     * Put a request's places on the coach's calendar. Families pay the coach directly, so
     * CoachNear takes nothing here. The requester's booking holds the slot as pending while
     * the coach waits for the deposit; other families get one once they're confirmed.
     */
    public function createFromAcceptedSession(SessionRequest $session, Coach $coach): void
    {
        $session->loadMissing(['players', 'requester']);

        $price = (float) ($session->price_per_player ?? 0);

        $players = $session->players->filter(fn (SessionRequestPlayer $player) => $player->holdsPlace());
        if ($players->isEmpty() && $session->requester_id) {
            $players = collect([(object) [
                'user_id' => $session->requester_id,
                'name' => $session->requester?->name ?? 'Player',
                'status' => SessionRequestPlayer::PENDING,
            ]]);
        }

        $group = $this->privateGroupForAcceptedSession($session, $coach, $players->count());

        foreach ($players as $player) {
            $athleteId = $player->user_id ?? null;
            $athleteName = $player->name ?? 'Player';

            $existing = Booking::query()
                ->where('session_request_id', $session->id)
                ->when(
                    $athleteId,
                    fn ($q) => $q->where('athlete_id', $athleteId),
                    fn ($q) => $q->whereNull('athlete_id')->where('athlete_name', $athleteName)
                )
                ->first();

            $payload = [
                'coach_id' => $coach->id,
                'athlete_id' => $athleteId,
                'location_id' => $session->location_id ?? $coach->location_id,
                'athlete_name' => $athleteName,
                'session_type' => $session->session_type ?? 'Private',
                'session_date' => $session->session_date?->toDateString(),
                'session_time' => $session->session_time,
                'duration_minutes' => 60,
                'amount' => $price,
                'platform_fee_amount' => 0,
                'coach_payout_amount' => $price,
                'payment_status' => Booking::PAID_DIRECTLY,
                'status' => $player->status === SessionRequestPlayer::CONFIRMED ? 'confirmed' : 'pending',
                'session_request_id' => $session->id,
                'group_session_id' => $group?->id,
                'max_players' => $group?->max_players,
            ];

            // Sessions paid through CoachNear before this flow keep their payment record.
            if ($existing?->payment_status === 'paid') {
                continue;
            }

            if ($existing) {
                $existing->update($payload);
            } else {
                Booking::query()->create(array_merge($payload, [
                    'reference' => Booking::generateReference(),
                ]));
            }
        }

        $group?->syncStatusFromRoster();
    }

    /**
     * The coach received this family's deposit, so their place is confirmed. The row lock
     * stops two confirmations taking the last place at the same moment.
     */
    public function confirmRequestPlayer(SessionRequest $session, int $playerId, Coach $coach): SessionRequestPlayer
    {
        return DB::transaction(function () use ($session, $playerId, $coach) {
            $locked = SessionRequest::query()->with('players')->lockForUpdate()->findOrFail($session->id);
            $player = $locked->players->firstWhere('id', $playerId);

            if (! $player || ! $player->isPending()) {
                throw ValidationException::withMessages(['player' => 'That player is no longer waiting for confirmation.']);
            }

            if (! $player->holdsPlace()) {
                $group = $this->groupForRequest($locked);
                $groupFull = $group && $group->spotsRemaining() === 0;

                if ($locked->isFull() || ($groupFull && $locked->max_players !== null)) {
                    throw ValidationException::withMessages([
                        'player' => 'This session is full. Raise the max players or decline this request.',
                    ]);
                }

                // No max was set, so the coach decides: make room on the calendar group.
                if ($groupFull) {
                    $group->increment('max_players');
                }
            }

            $player->update([
                'status' => SessionRequestPlayer::CONFIRMED,
                'confirmed_at' => now(),
            ]);

            $updated = $locked->fresh(['players', 'requester']);
            $updated->update([
                'status' => $player->isRequester() ? 'confirmed' : $updated->status,
                'looking_for' => $updated->spotsLeft(),
            ]);
            $this->createFromAcceptedSession($updated, $coach);

            return $player;
        });
    }

    public function declineRequestPlayer(SessionRequest $session, int $playerId): SessionRequestPlayer
    {
        return DB::transaction(function () use ($session, $playerId) {
            $locked = SessionRequest::query()->with('players')->lockForUpdate()->findOrFail($session->id);
            $player = $locked->players->firstWhere('id', $playerId);

            if (! $player || ! $player->isPending() || $player->isRequester()) {
                throw ValidationException::withMessages(['player' => 'That player is no longer waiting for confirmation.']);
            }

            $player->update(['status' => SessionRequestPlayer::DECLINED]);

            return $player;
        });
    }

    private function groupForRequest(SessionRequest $session): ?CoachGroupSession
    {
        $id = Booking::query()
            ->where('session_request_id', $session->id)
            ->whereNotNull('group_session_id')
            ->value('group_session_id');

        return $id ? CoachGroupSession::query()->find($id) : null;
    }

    /**
     * A cancelled booking frees its request place, so the session's spots stay right.
     * The session itself ends with the whole group, or with a 1-on-1's only booking.
     */
    private function releaseRequestPlace(Booking $booking, bool $wholeSession): void
    {
        $session = $booking->sessionRequest;
        if (! $session) {
            return;
        }

        $places = $session->players()->whereIn('status', [SessionRequestPlayer::PENDING, SessionRequestPlayer::CONFIRMED]);
        if (! $wholeSession) {
            $places->where('user_id', $booking->athlete_id);
        }
        $places->update(['status' => SessionRequestPlayer::CANCELLED]);

        if ($wholeSession) {
            $session->update(['status' => 'cancelled']);

            return;
        }

        $session->unsetRelation('players');
        $session->update(['looking_for' => $session->spotsLeft()]);
    }

    /**
     * Group requests become a private group session on the coach's calendar: the
     * booked places are reserved, and the coach can later open spare spots to the public.
     */
    private function privateGroupForAcceptedSession(SessionRequest $session, Coach $coach, int $playerCount): ?CoachGroupSession
    {
        $maxPlayers = (int) ($session->max_players ?? 0);
        $isGroup = CoachGroupSession::isGroupType($session->session_type) || $maxPlayers > 1 || $playerCount > 1;
        if (! $isGroup || ! $session->session_date || ! $session->session_time) {
            return null;
        }

        $existingId = Booking::query()
            ->where('session_request_id', $session->id)
            ->whereNotNull('group_session_id')
            ->value('group_session_id');

        if ($existingId && ($existing = CoachGroupSession::query()->find($existingId))) {
            return $existing;
        }

        return CoachGroupSession::query()->create([
            'coach_id' => $coach->id,
            'location_id' => $session->location_id ?? $coach->location_id,
            'session_type' => $session->session_type ?: 'Group training',
            'session_date' => $session->session_date->toDateString(),
            'session_time' => $session->session_time,
            'duration_minutes' => SessionRequest::defaultDurationMinutes(),
            'max_players' => max(2, $maxPlayers, $playerCount),
            'status' => 'open',
            'is_public' => false,
            'age_range' => $session->age_range,
            'sport' => $session->sport,
            'price_per_player' => (float) ($session->price_per_player ?? $coach->rate ?? 0),
        ]);
    }

    /**
     * @param  array{
     *   date: string,
     *   time: string,
     *   location_id: int,
     *   duration_minutes?: int,
     *   session_type?: string,
     *   group_session_id?: int|null
     * }  $slot
     */
    public function createDirectBooking(Coach $coach, User $athlete, array $slot, ?string $paymentIntentId = null, ?float $feePerSession = null): Booking
    {
        $date = $slot['date'];
        $time = substr((string) $slot['time'], 0, 5);
        $duration = max(30, (int) ($slot['duration_minutes'] ?? 60));
        $locationId = (int) $slot['location_id'];
        $groupId = ! empty($slot['group_session_id']) ? (int) $slot['group_session_id'] : null;

        if ($groupId) {
            throw ValidationException::withMessages([
                'slot' => 'Use Request to Join for group sessions.',
            ]);
        }

        return DB::transaction(function () use ($coach, $athlete, $slot, $date, $time, $duration, $locationId, $paymentIntentId, $feePerSession) {
            $this->lockCoach($coach);
            $match = $this->matchOpenSlot($coach, $slot);
            $quote = $this->multiSessionQuote($coach, 1, $athlete, $feePerSession);

            return Booking::query()->create([
                'reference' => Booking::generateReference(),
                'session_request_id' => null,
                'coach_id' => $coach->id,
                'athlete_id' => $athlete->id,
                'location_id' => $locationId,
                'athlete_name' => $athlete->name,
                'session_type' => $slot['session_type'] ?? 'Private 1-on-1',
                'session_date' => $date,
                'session_time' => $time,
                'duration_minutes' => (int) ($match['duration_minutes'] ?? $duration),
                'status' => 'confirmed',
            ] + $this->paymentFields($quote['rate'], $quote['fee_per_session'], $paymentIntentId, $athlete));
        });
    }

    /**
     * Families pay the coach directly. CoachNear only charges non-members its fee, per session
     * (never per player), and nothing on free sessions.
     *
     * @return array{sessions: int, session_amount: float, fee_per_session: float, convenience_fee: float, total: float}
     */
    private function quote(float $sessionAmount, int $sessions, ?User $payer, ?float $feePerSession = null): array
    {
        $sessions = max(1, $sessions);
        $perSession = $sessionAmount > 0 ? ($feePerSession ?? User::convenienceFeeFor($payer)) : 0.0;
        $fee = round($perSession * $sessions, 2);

        return [
            'sessions' => $sessions,
            'session_amount' => round($sessionAmount, 2),
            'fee_per_session' => $perSession,
            'convenience_fee' => $fee,
            'total' => round($sessionAmount + $fee, 2),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentFields(float $price, float $fee, ?string $paymentIntentId, User $payer): array
    {
        return [
            'amount' => $price,
            'platform_fee_amount' => $fee,
            // With the booking fee off there is nothing to waive, so no fee status at all.
            'fee_status' => match (true) {
                $fee > 0 => $paymentIntentId ? 'paid' : 'sample',
                User::bookingFee() <= 0 => null,
                $price > 0 && $payer->hasActiveSubscription() => 'waived',
                $price > 0 && User::feeWaivedUntil() => 'offer',
                default => null,
            },
            'coach_payout_amount' => $price,
            'stripe_payment_intent_id' => $fee > 0 ? $paymentIntentId : null,
            'payment_status' => Booking::PAID_DIRECTLY,
        ];
    }

    /** One booking at a time per coach, so two families can't both get the same open time. */
    private function lockCoach(Coach $coach): void
    {
        Coach::query()->whereKey($coach->id)->lockForUpdate()->first();
    }

    /**
     * Quote for one or more 1-on-1 sessions: rate × sessions for the coach, plus the fee per session.
     *
     * @return array{rate: float, sessions: int, session_amount: float, fee_per_session: float, convenience_fee: float, total: float}
     */
    public function multiSessionQuote(Coach $coach, int $sessions, ?User $payer = null, ?float $feePerSession = null): array
    {
        $rate = (float) ($coach->rate ?? 0);

        return ['rate' => $rate] + $this->quote($rate * max(1, $sessions), $sessions, $payer, $feePerSession);
    }

    /**
     * Every requested date/time must be an open slot right now, and the picks must not
     * overlap each other. Returns the matched slots (with real durations).
     *
     * @param  list<array{date: string, time: string, location_id: int, duration_minutes?: int}>  $slots
     * @return list<array<string, mixed>>
     */
    public function assertSlotsBookable(Coach $coach, array $slots): array
    {
        $max = (int) config('coachnow.booking.max_sessions_per_checkout', 24);
        if ($slots === [] || count($slots) > $max) {
            throw ValidationException::withMessages(['slots' => "Choose between 1 and {$max} sessions."]);
        }

        $horizon = now()->startOfDay()->addDays((int) config('coachnow.booking.horizon_days', 180));
        $matched = [];
        foreach ($slots as $slot) {
            if (Carbon::parse($slot['date'])->gt($horizon)) {
                throw ValidationException::withMessages(['slots' => 'Sessions can be booked up to '.$horizon->format('M j, Y').'.']);
            }

            try {
                $match = $this->matchOpenSlot($coach, $slot);
            } catch (ValidationException) {
                $when = Carbon::parse($slot['date'].' '.substr((string) $slot['time'], 0, 5))->format('D, M j \a\t g:i A');
                throw ValidationException::withMessages(['slots' => "{$when} is no longer available. Remove it and try again."]);
            }

            foreach ($matched as $other) {
                if ($other['date'] === $match['date'] && SessionRequest::timesOverlap(
                    $other['time'], (int) $other['duration_minutes'], $match['time'], (int) $match['duration_minutes']
                )) {
                    throw ValidationException::withMessages(['slots' => 'Two of your picks overlap on '.Carbon::parse($match['date'])->format('D, M j').'.']);
                }
            }
            $matched[] = $match;
        }

        return $matched;
    }

    /**
     * Book several 1-on-1 sessions in one checkout (picked dates, or a weekly series).
     * The CoachNear fee is recorded on every session.
     *
     * @param  list<array{date: string, time: string, location_id: int, duration_minutes?: int}>  $slots
     * @return list<Booking>
     */
    public function createMultipleDirectBookings(Coach $coach, User $athlete, array $slots, bool $recurring = false, ?string $paymentIntentId = null, ?string $sessionType = null, ?float $feePerSession = null): array
    {
        $sessionType = $coach->resolveSessionType($sessionType);

        return DB::transaction(function () use ($coach, $athlete, $slots, $recurring, $paymentIntentId, $sessionType, $feePerSession) {
            $this->lockCoach($coach);
            $matched = collect($this->assertSlotsBookable($coach, $slots))
                ->sortBy(fn ($m) => $m['date'].' '.$m['time'])
                ->values();
            $quote = $this->multiSessionQuote($coach, $matched->count(), $athlete, $feePerSession);
            $seriesId = $recurring ? (string) Str::uuid() : null;

            return $matched->map(function (array $match) use ($coach, $athlete, $quote, $seriesId, $paymentIntentId, $sessionType) {
                return Booking::query()->create([
                    'reference' => Booking::generateReference(),
                    'coach_id' => $coach->id,
                    'athlete_id' => $athlete->id,
                    'location_id' => (int) $match['location_id'],
                    'athlete_name' => $athlete->name,
                    'session_type' => $sessionType,
                    'session_date' => $match['date'],
                    'session_time' => $match['time'],
                    'duration_minutes' => (int) $match['duration_minutes'],
                    'status' => 'confirmed',
                    'series_id' => $seriesId,
                ] + $this->paymentFields($quote['rate'], $quote['fee_per_session'], $paymentIntentId, $athlete));
            })->all();
        });
    }

    /**
     * Price for one family on a public group: per-player price × players for the coach,
     * plus one CoachNear fee (it's one session).
     *
     * @return array{price_per_player: float, sessions: int, session_amount: float, fee_per_session: float, convenience_fee: float, total: float}
     */
    public function groupCheckoutQuote(CoachGroupSession $group, int $playerCount, ?User $payer = null, ?float $feePerSession = null): array
    {
        $price = $group->price_per_player !== null
            ? (float) $group->price_per_player
            : (float) ($group->coach?->rate ?? 0);

        // Adding a player later is still the same session, so the fee isn't charged again.
        if ($feePerSession === null && $payer && Booking::query()
            ->where('group_session_id', $group->id)
            ->where('athlete_id', $payer->id)
            ->whereIn('fee_status', ['paid', 'sample'])
            ->exists()) {
            $feePerSession = 0.0;
        }

        return ['price_per_player' => $price] + $this->quote($price * max(1, $playerCount), 1, $payer, $feePerSession);
    }

    /**
     * @param  list<string>  $playerNames
     */
    public function assertGroupJoinable(Coach $coach, CoachGroupSession $group, User $athlete, array $playerNames): void
    {
        if ((int) $group->coach_id !== (int) $coach->id) {
            throw ValidationException::withMessages(['slot' => 'That group session belongs to a different coach.']);
        }

        if (! $group->is_public) {
            throw ValidationException::withMessages(['slot' => 'That group session is private and not open for joining.']);
        }

        if (! $group->isJoinable()) {
            throw ValidationException::withMessages(['slot' => 'That group session is full or no longer open.']);
        }

        $count = count($playerNames);
        if ($count < 1) {
            throw ValidationException::withMessages(['players' => 'Add at least one player.']);
        }

        $spots = $group->spotsRemaining();
        if ($count > $spots) {
            throw ValidationException::withMessages([
                'players' => "Only {$spots} spot".($spots === 1 ? '' : 's').' left in this group session.',
            ]);
        }

        $existing = $group->activeBookings()
            ->where(fn ($q) => $q->where('athlete_id', $athlete->id)->orWhereIn('athlete_name', $playerNames))
            ->pluck('athlete_name')
            ->map(fn ($name) => strtolower(trim((string) $name)))
            ->all();

        foreach ($playerNames as $name) {
            if (in_array(strtolower($name), $existing, true)) {
                throw ValidationException::withMessages(['players' => "{$name} is already booked on this group session."]);
            }
        }
    }

    /**
     * Parent books one or more players onto a public group session in one transaction.
     * It's one session, so the CoachNear fee is recorded once, on the first player's booking.
     *
     * @param  list<string>  $playerNames
     * @return list<Booking>
     */
    public function joinGroupSession(Coach $coach, User $athlete, int $groupSessionId, array $playerNames, ?string $paymentIntentId = null, ?float $feePerSession = null): array
    {
        // Booking a coach's Open Group Session is a Family membership feature.
        if (! $athlete->hasMemberAccess()) {
            throw ValidationException::withMessages(['membership' => self::groupMembersOnlyMessage()]);
        }

        $playerNames = array_values(array_unique(array_filter(array_map(
            fn ($name) => trim((string) $name),
            $playerNames
        ))));

        return DB::transaction(function () use ($coach, $athlete, $groupSessionId, $playerNames, $paymentIntentId, $feePerSession) {
            $group = CoachGroupSession::query()
                ->with('coach')
                ->whereKey($groupSessionId)
                ->lockForUpdate()
                ->firstOrFail();

            $this->assertGroupJoinable($coach, $group, $athlete, $playerNames);

            return $this->createGroupBookings($coach, $athlete, $group, $playerNames, $paymentIntentId, $feePerSession);
        });
    }

    /**
     * Quote for a parent booking a new private group on an open Book Now slot.
     *
     * @return array{price_per_player: float, sessions: int, session_amount: float, fee_per_session: float, convenience_fee: float, total: float}
     */
    public function newGroupCheckoutQuote(Coach $coach, int $playerCount, ?User $payer = null): array
    {
        $price = (float) ($coach->group_rate ?? 0);

        return ['price_per_player' => $price] + $this->quote($price * max(1, $playerCount), 1, $payer);
    }

    /**
     * @param  list<string>  $playerNames
     * @return array<string, mixed> The open slot being booked.
     */
    public function assertNewGroupBookable(Coach $coach, array $slot, array $playerNames): array
    {
        if (! $coach->offersGroupBooking()) {
            throw ValidationException::withMessages(['slot' => 'This coach doesn’t offer group bookings yet.']);
        }

        $count = count($playerNames);
        if ($count < 2) {
            throw ValidationException::withMessages(['players' => 'A group booking needs at least 2 players.']);
        }

        if ($count > (int) $coach->max_group_size) {
            throw ValidationException::withMessages([
                'players' => 'This coach takes up to '.(int) $coach->max_group_size.' players per group.',
            ]);
        }

        return $this->matchOpenSlot($coach, $slot);
    }

    /**
     * Parent books an open slot for 2+ players. The group starts private — the places
     * are reserved and nothing is advertised until the coach opens spare spots.
     *
     * @param  array{date: string, time: string, location_id: int, duration_minutes?: int}  $slot
     * @param  list<string>  $playerNames
     * @return list<Booking>
     */
    public function createPrivateGroupBooking(Coach $coach, User $athlete, array $slot, array $playerNames, ?string $paymentIntentId = null, ?float $feePerSession = null): array
    {
        $playerNames = array_values(array_unique(array_filter(array_map(
            fn ($name) => trim((string) $name),
            $playerNames
        ))));

        return DB::transaction(function () use ($coach, $athlete, $slot, $playerNames, $paymentIntentId, $feePerSession) {
            $this->lockCoach($coach);
            $match = $this->assertNewGroupBookable($coach, $slot, $playerNames);
            $group = CoachGroupSession::query()->create([
                'coach_id' => $coach->id,
                'location_id' => (int) $match['location_id'],
                'session_type' => 'Group training',
                'sport' => $coach->sportsList()[0] ?? ($coach->sport ?: null),
                'session_date' => $match['date'],
                'session_time' => $match['time'],
                'duration_minutes' => (int) $match['duration_minutes'],
                'max_players' => max(count($playerNames), (int) $coach->max_group_size),
                'status' => 'open',
                'is_public' => false,
                'price_per_player' => (float) $coach->group_rate,
            ]);
            $group->setRelation('coach', $coach);

            return $this->createGroupBookings($coach, $athlete, $group, $playerNames, $paymentIntentId, $feePerSession);
        });
    }

    /**
     * One booking per player; the CoachNear fee is recorded once, on the first booking.
     *
     * @param  list<string>  $playerNames
     * @return list<Booking>
     */
    private function createGroupBookings(Coach $coach, User $athlete, CoachGroupSession $group, array $playerNames, ?string $paymentIntentId, ?float $feePerSession = null): array
    {
        $quote = $this->groupCheckoutQuote($group, count($playerNames), $athlete, $feePerSession);
        $price = $quote['price_per_player'];
        $bookings = [];

        foreach ($playerNames as $index => $name) {
            $fee = $index === 0 ? $quote['convenience_fee'] : 0.0;
            $bookings[] = Booking::query()->create([
                'reference' => Booking::generateReference(),
                'coach_id' => $coach->id,
                'athlete_id' => $athlete->id,
                'location_id' => $group->location_id,
                'athlete_name' => $name,
                'session_type' => $group->session_type,
                'session_date' => $group->session_date?->toDateString(),
                'session_time' => $group->session_time,
                'duration_minutes' => $group->durationMinutes(),
                'status' => 'confirmed',
                'notes' => $group->notes,
                'max_players' => $group->max_players,
                'group_session_id' => $group->id,
            ] + $this->paymentFields($price, $fee, $paymentIntentId, $athlete));
        }

        $group->syncStatusFromRoster();

        return $bookings;
    }

    /**
     * @param  array{date: string, time: string, location_id: int, duration_minutes?: int}  $slot
     * @return array<string, mixed>
     */
    private function matchOpenSlot(Coach $coach, array $slot): array
    {
        $date = Carbon::parse($slot['date'])->toDateString();
        $time = substr((string) $slot['time'], 0, 5);
        $duration = max(30, (int) ($slot['duration_minutes'] ?? 60));
        $locationId = (int) $slot['location_id'];

        $open = app(CoachAvailabilityService::class)
            ->openSlotsForCoach($coach, Carbon::parse($date), Carbon::parse($date), $duration);

        $match = collect($open)->first(fn (array $row) => $row['date'] === $date
            && $row['time'] === $time
            && (int) $row['location_id'] === $locationId
            && empty($row['group_session_id']));

        if (! $match) {
            throw ValidationException::withMessages([
                'slot' => 'That time is no longer available. Pick another slot.',
            ]);
        }

        return $match;
    }

    /**
     * Parent requests to join an open group session (coach must accept).
     * Legacy flow — new joins book instantly via joinGroupSession().
     */
    public function requestJoinGroupSession(Coach $coach, User $athlete, int $groupSessionId, ?string $notes = null): GroupJoinRequest
    {
        $group = CoachGroupSession::query()
            ->where('coach_id', $coach->id)
            ->whereKey($groupSessionId)
            ->firstOrFail();

        if (! $group->is_public) {
            throw ValidationException::withMessages([
                'slot' => 'That group session is private and not open for joining.',
            ]);
        }

        if (! $group->isJoinable()) {
            throw ValidationException::withMessages([
                'slot' => 'That group session is full or no longer open.',
            ]);
        }

        $alreadyBooked = $group->activeBookings()
            ->where('athlete_id', $athlete->id)
            ->exists();

        if ($alreadyBooked) {
            throw ValidationException::withMessages([
                'slot' => 'You’re already booked on this group session.',
            ]);
        }

        $existing = GroupJoinRequest::query()
            ->where('group_session_id', $group->id)
            ->where('athlete_id', $athlete->id)
            ->first();

        if ($existing && $existing->status === 'pending') {
            return $existing;
        }

        if ($existing && $existing->status === 'accepted') {
            throw ValidationException::withMessages([
                'slot' => 'You’re already booked on this group session.',
            ]);
        }

        return GroupJoinRequest::query()->updateOrCreate(
            [
                'group_session_id' => $group->id,
                'athlete_id' => $athlete->id,
            ],
            [
                'athlete_name' => $athlete->name,
                'notes' => $notes,
                'status' => 'pending',
            ]
        );
    }

    /**
     * @param  array{
     *   athlete_id?: int|null,
     *   player_name?: string|null,
     *   date: string,
     *   time: string,
     *   location_id: int,
     *   duration_minutes?: int,
     *   session_type?: string,
     *   amount?: float|null,
     *   notes?: string|null,
     *   max_players?: int|null,
     *   force_double_book?: bool
     * }  $data
     */
    public function createCoachBooking(Coach $coach, array $data): Booking
    {
        $athleteId = ! empty($data['athlete_id']) ? (int) $data['athlete_id'] : null;
        $playerName = trim((string) ($data['player_name'] ?? ''));
        $date = $data['date'];
        $time = substr((string) $data['time'], 0, 5);
        $duration = max(30, (int) ($data['duration_minutes'] ?? 60));
        $locationId = (int) $data['location_id'];
        $sessionType = (string) ($data['session_type'] ?? 'Private 1-on-1');
        $notes = isset($data['notes']) ? trim((string) $data['notes']) : null;
        $force = ! empty($data['force_double_book']);
        $isGroup = CoachGroupSession::isGroupType($sessionType);
        $maxPlayers = $isGroup
            ? max(2, (int) ($data['max_players'] ?? 4))
            : null;
        $ageRange = $isGroup ? ($data['age_range'] ?? null) : null;
        $sport = $isGroup ? ($data['sport'] ?? null) ?: ($coach->sportsList()[0] ?? null) : null;
        $pricePerPlayer = $isGroup && array_key_exists('price_per_player', $data) && $data['price_per_player'] !== null && $data['price_per_player'] !== ''
            ? (float) $data['price_per_player']
            : ($isGroup ? (float) ($coach->rate ?? 0) : null);
        $isPublic = $isGroup ? (bool) ($data['is_public'] ?? false) : false;

        if ($isPublic && blank($ageRange)) {
            throw ValidationException::withMessages([
                'age_range' => 'Set an age range before opening this group to the public.',
            ]);
        }

        $athlete = null;
        if ($athleteId) {
            $athlete = User::query()
                ->whereKey($athleteId)
                ->where('role', User::ROLE_ATHLETE)
                ->first();

            if (! $athlete) {
                throw ValidationException::withMessages([
                    'athlete_id' => 'That player account was not found.',
                ]);
            }

            $playerName = $athlete->name;
        }

        if ($playerName === '') {
            throw ValidationException::withMessages([
                'player_name' => 'Choose a roster player or enter a client name.',
            ]);
        }

        $this->assertAthleteAndPersonalClear($athleteId, $date, $time, $duration, $coach->id);

        if (! $force && $this->coachHasExclusiveOverlap($coach->id, $date, $time, $duration)) {
            throw ValidationException::withMessages([
                'time' => 'This session overlaps with an existing booking. Would you like to continue and double-book this time?',
                'double_book' => '1',
            ]);
        }

        $amount = array_key_exists('amount', $data) && $data['amount'] !== null
            ? (float) $data['amount']
            : (float) ($pricePerPlayer ?? $coach->rate ?? 0);

        return DB::transaction(function () use ($coach, $athlete, $playerName, $date, $time, $duration, $locationId, $sessionType, $notes, $isGroup, $maxPlayers, $amount, $ageRange, $pricePerPlayer, $isPublic, $sport) {
            $groupId = null;
            if ($isGroup) {
                $group = CoachGroupSession::query()->create([
                    'coach_id' => $coach->id,
                    'location_id' => $locationId,
                    'session_type' => $sessionType,
                    'session_date' => $date,
                    'session_time' => $time,
                    'duration_minutes' => $duration,
                    'max_players' => $maxPlayers,
                    'notes' => $notes,
                    'status' => 'open',
                    'is_public' => $isPublic,
                    'age_range' => $ageRange,
                    'sport' => $sport,
                    'price_per_player' => $pricePerPlayer,
                ]);
                $groupId = $group->id;
            }

            $booking = Booking::query()->create([
                'reference' => Booking::generateReference(),
                'session_request_id' => null,
                'coach_id' => $coach->id,
                'athlete_id' => $athlete?->id,
                'location_id' => $locationId,
                'athlete_name' => $playerName,
                'session_type' => $sessionType,
                'session_date' => $date,
                'session_time' => $time,
                'duration_minutes' => $duration,
                'amount' => $amount,
                'status' => 'confirmed',
                'notes' => $notes,
                'max_players' => $maxPlayers,
                'group_session_id' => $groupId,
            ]);

            if ($groupId) {
                CoachGroupSession::query()->whereKey($groupId)->first()?->syncStatusFromRoster();
            }

            return $booking;
        });
    }

    /**
     * @param  array{
     *   session_date?: string,
     *   session_time?: string,
     *   duration_minutes?: int,
     *   location_id?: int,
     *   session_type?: string,
     *   notes?: string|null,
     *   max_players?: int|null,
     *   athlete_id?: int|null,
     *   player_name?: string|null,
     *   force_double_book?: bool,
     *   add_players?: list<array{athlete_id?:int|null,player_name?:string|null}>
     * }  $data
     */
    public function updateCoachBooking(Coach $coach, Booking $booking, array $data): Booking
    {
        if ((int) $booking->coach_id !== (int) $coach->id) {
            abort(403);
        }

        $group = $booking->group_session_id
            ? CoachGroupSession::query()->whereKey($booking->group_session_id)->first()
            : null;

        $date = $data['session_date'] ?? $booking->session_date?->toDateString();
        $time = substr((string) ($data['session_time'] ?? $booking->session_time), 0, 5);
        $duration = max(30, (int) ($data['duration_minutes'] ?? $booking->duration_minutes ?? 60));
        $locationId = (int) ($data['location_id'] ?? $booking->location_id);
        $sessionType = (string) ($data['session_type'] ?? $booking->session_type);
        $notes = array_key_exists('notes', $data) ? trim((string) ($data['notes'] ?? '')) : $booking->notes;
        $force = ! empty($data['force_double_book']);
        $isGroup = CoachGroupSession::isGroupType($sessionType) || $group !== null;
        $maxPlayers = $isGroup
            ? max(2, (int) ($data['max_players'] ?? $group?->max_players ?? $booking->max_players ?? 4))
            : null;
        $sport = $isGroup
            ? (array_key_exists('sport', $data) ? ($data['sport'] ?: null) : $group?->sport)
            : null;
        $ageRange = $isGroup
            ? (array_key_exists('age_range', $data) ? ($data['age_range'] ?: null) : $group?->age_range)
            : null;
        $pricePerPlayer = $isGroup
            ? (array_key_exists('price_per_player', $data)
                ? ($data['price_per_player'] !== null && $data['price_per_player'] !== '' ? (float) $data['price_per_player'] : null)
                : ($group?->price_per_player !== null ? (float) $group->price_per_player : (float) ($coach->rate ?? 0)))
            : null;
        $isPublic = $isGroup
            ? (array_key_exists('is_public', $data) ? (bool) $data['is_public'] : (bool) ($group?->is_public ?? false))
            : false;

        if ($isPublic && blank($ageRange)) {
            throw ValidationException::withMessages([
                'age_range' => 'Set an age range before opening this group to the public.',
            ]);
        }

        $ignoreBookingIds = $group
            ? $group->bookings()->pluck('id')->all()
            : [$booking->id];
        $ignoreGroupId = $group?->id;

        $athleteId = array_key_exists('athlete_id', $data)
            ? (! empty($data['athlete_id']) ? (int) $data['athlete_id'] : null)
            : $booking->athlete_id;
        $playerName = array_key_exists('player_name', $data)
            ? trim((string) ($data['player_name'] ?? ''))
            : (string) $booking->athlete_name;

        if ($athleteId) {
            $athlete = User::query()->whereKey($athleteId)->where('role', User::ROLE_ATHLETE)->first();
            if ($athlete) {
                $playerName = $athlete->name;
            }
        }

        // A session that came from a request would otherwise clash with that same request.
        $ignoreRequestId = Booking::query()
            ->whereIn('id', $ignoreBookingIds)
            ->whereNotNull('session_request_id')
            ->value('session_request_id');

        $this->assertAthleteAndPersonalClear(
            $athleteId ? (int) $athleteId : 0,
            $date,
            $time,
            $duration,
            $coach->id,
            $ignoreRequestId ? (int) $ignoreRequestId : null,
            $ignoreBookingIds
        );

        if (! $force && $this->coachHasExclusiveOverlap($coach->id, $date, $time, $duration, $ignoreBookingIds, $ignoreGroupId)) {
            throw ValidationException::withMessages([
                'time' => 'This session overlaps with an existing booking. Would you like to continue and double-book this time?',
                'double_book' => '1',
            ]);
        }

        return DB::transaction(function () use (
            $booking, $group, $date, $time, $duration, $locationId, $sessionType,
            $notes, $isGroup, $maxPlayers, $athleteId, $playerName, $data, $coach,
            $ageRange, $pricePerPlayer, $isPublic, $sport
        ) {
            if ($isGroup) {
                if (! $group) {
                    $group = CoachGroupSession::query()->create([
                        'coach_id' => $coach->id,
                        'location_id' => $locationId,
                        'session_type' => $sessionType,
                        'session_date' => $date,
                        'session_time' => $time,
                        'duration_minutes' => $duration,
                        'max_players' => $maxPlayers,
                        'notes' => $notes,
                        'status' => 'open',
                        'is_public' => $isPublic,
                        'age_range' => $ageRange,
                        'sport' => $sport,
                        'price_per_player' => $pricePerPlayer,
                    ]);
                    $booking->group_session_id = $group->id;
                } else {
                    $group->fill([
                        'location_id' => $locationId,
                        'session_type' => $sessionType,
                        'session_date' => $date,
                        'session_time' => $time,
                        'duration_minutes' => $duration,
                        'max_players' => $maxPlayers,
                        'notes' => $notes,
                        'is_public' => $isPublic,
                        'age_range' => $ageRange,
                        'sport' => $sport,
                        'price_per_player' => $pricePerPlayer,
                    ]);
                    if ($isPublic) {
                        $group->ensureShareToken();
                    }
                    $group->save();
                    $group->activeBookings()->update([
                        'session_date' => $date,
                        'session_time' => $time,
                        'duration_minutes' => $duration,
                        'location_id' => $locationId,
                        'session_type' => $sessionType,
                        'max_players' => $maxPlayers,
                        'notes' => $notes,
                    ]);
                }

                foreach ($data['add_players'] ?? [] as $player) {
                    $this->addPlayerToGroup($coach, $group->fresh(), $player, true);
                }

                $group->fresh()?->syncStatusFromRoster();
            }

            $booking->fill([
                'athlete_id' => $athleteId,
                'athlete_name' => $playerName !== '' ? $playerName : $booking->athlete_name,
                'session_date' => $date,
                'session_time' => $time,
                'duration_minutes' => $duration,
                'location_id' => $locationId,
                'session_type' => $sessionType,
                'notes' => $notes,
                'max_players' => $maxPlayers,
                'group_session_id' => $isGroup ? ($group?->id ?? $booking->group_session_id) : null,
            ])->save();

            return $booking->fresh(['athlete', 'location', 'groupSession']);
        });
    }

    /**
     * @param  array{athlete_id?:int|null,player_name?:string|null}  $player
     */
    public function addPlayerToGroup(Coach $coach, CoachGroupSession $group, array $player, bool $force = false): Booking
    {
        if ((int) $group->coach_id !== (int) $coach->id) {
            abort(403);
        }

        if (! $group->isJoinable() && ! $force) {
            throw ValidationException::withMessages([
                'player_name' => 'This group session is full.',
            ]);
        }

        $athleteId = ! empty($player['athlete_id']) ? (int) $player['athlete_id'] : null;
        $playerName = trim((string) ($player['player_name'] ?? ''));
        $athlete = null;

        if ($athleteId) {
            $athlete = User::query()->whereKey($athleteId)->where('role', User::ROLE_ATHLETE)->first();
            if ($athlete) {
                $playerName = $athlete->name;
            }
        }

        if ($playerName === '') {
            throw ValidationException::withMessages([
                'player_name' => 'Enter a player name.',
            ]);
        }

        $duplicate = $group->activeBookings()
            ->when($athleteId, fn ($q) => $q->where('athlete_id', $athleteId))
            ->when(! $athleteId, fn ($q) => $q->where('athlete_name', $playerName))
            ->exists();

        if ($duplicate) {
            throw ValidationException::withMessages([
                'player_name' => 'That player is already on this session.',
            ]);
        }

        $booking = Booking::query()->create([
            'reference' => Booking::generateReference(),
            'coach_id' => $coach->id,
            'athlete_id' => $athlete?->id,
            'location_id' => $group->location_id,
            'athlete_name' => $playerName,
            'session_type' => $group->session_type,
            'session_date' => $group->session_date?->toDateString(),
            'session_time' => $group->session_time,
            'duration_minutes' => $group->durationMinutes(),
            'amount' => (float) ($coach->rate ?? 0),
            'status' => 'confirmed',
            'notes' => $group->notes,
            'max_players' => $group->max_players,
            'group_session_id' => $group->id,
        ]);

        $group->syncStatusFromRoster();

        return $booking;
    }

    public function removePlayerFromGroup(Coach $coach, Booking $booking): void
    {
        if ((int) $booking->coach_id !== (int) $coach->id || ! $booking->group_session_id) {
            abort(403);
        }

        $group = $booking->groupSession;
        $booking->update(['status' => 'cancelled']);
        $this->releaseRequestPlace($booking, false);
        $group?->syncStatusFromRoster();
        $this->refundFeesAfterCoachCancel([$booking->fresh()]);
    }

    public function moveCoachBooking(
        Coach $coach,
        Booking $booking,
        string $date,
        string $time,
        bool $forceDoubleBook = false,
    ): Booking {
        return $this->updateCoachBooking($coach, $booking, [
            'session_date' => $date,
            'session_time' => substr($time, 0, 5),
            'force_double_book' => $forceDoubleBook,
        ]);
    }

    /**
     * Parent cancels one player's booking. The coach handles any session money paid to them,
     * and the CoachNear fee stays. Frees the group spot if any.
     */
    public function cancelByAthlete(User $athlete, Booking $booking): void
    {
        if ($reason = $booking->athleteCancelBlockReason($athlete)) {
            throw ValidationException::withMessages(['booking' => $reason]);
        }

        DB::transaction(function () use ($booking) {
            $booking->forceFill(['status' => 'cancelled'])->save();
            $booking->groupSession?->syncStatusFromRoster();
        });
    }

    /**
     * The coach cancelled, so the family shouldn't lose the CoachNear fee. A problem at Stripe
     * never blocks the cancellation; it's logged for the admin to refund by hand.
     *
     * @param  iterable<Booking>  $bookings  Bookings that were just cancelled.
     * @return array<int, float> Fee refunded, by booking id.
     */
    public function refundFeesAfterCoachCancel(iterable $bookings): array
    {
        $stripe = app(StripeService::class);
        $refunded = [];

        if (! config('coachnow.payments.refund_fee_on_coach_cancel', true) || ! $stripe->enabled()) {
            return $refunded;
        }

        foreach ($bookings as $cancelled) {
            $booking = $this->feeBookingFor($cancelled);
            if (! $booking) {
                continue;
            }
            $cents = (int) round(((float) $booking->platform_fee_amount) * 100);
            // Tidying up a past session isn't cancelling it.
            if ($booking->startsAt()?->isPast() ?? true) {
                continue;
            }

            try {
                $stripe->refundPaymentIntent($booking->stripe_payment_intent_id, $cents, [
                    'booking_reference' => (string) $booking->reference,
                    'reason' => 'coach_cancelled',
                ], 'booking-fee-refund-'.$booking->id);
                $booking->forceFill(['fee_status' => 'refunded'])->save();
                $refunded[$cancelled->id] = $cents / 100;
            } catch (\Stripe\Exception\ApiErrorException $e) {
                report($e);
            }
        }

        return $refunded;
    }

    /**
     * The booking holding the paid fee. In a group, one fee covers all of a family's players, so
     * it's only given back once none of them has a place left.
     */
    private function feeBookingFor(Booking $cancelled): ?Booking
    {
        if (! $cancelled->group_session_id) {
            $holder = $cancelled;
        } else {
            $family = Booking::query()
                ->where('group_session_id', $cancelled->group_session_id)
                ->where('athlete_id', $cancelled->athlete_id)
                ->get();
            if (! $cancelled->athlete_id || $family->contains(fn (Booking $b) => $b->status !== 'cancelled')) {
                return null;
            }
            $holder = $family->first(fn (Booking $b) => $b->fee_status === 'paid');
        }

        return $holder && $holder->fee_status === 'paid' && (float) $holder->platform_fee_amount > 0 && $holder->stripe_payment_intent_id
            ? $holder
            : null;
    }

    /**
     * Coach cancels every upcoming session in a parent's weekly series. The coach sorts out any
     * session money directly; the CoachNear fees for those sessions are refunded.
     *
     * @return array{cancelled: list<Booking>, refunded: float}
     */
    public function cancelSeriesByCoach(Coach $coach, string $seriesId): array
    {
        $upcoming = Booking::query()
            ->where('coach_id', $coach->id)
            ->where('series_id', $seriesId)
            ->upcoming()
            ->get();

        foreach ($upcoming as $booking) {
            $booking->status = 'cancelled';
            $booking->save();
        }

        return ['cancelled' => $upcoming->all(), 'refunded' => array_sum($this->refundFeesAfterCoachCancel($upcoming))];
    }

    /**
     * @return array{cancelled: list<Booking>, refunds: array<int, float>}
     */
    public function cancelCoachBooking(Coach $coach, Booking $booking): array
    {
        if ((int) $booking->coach_id !== (int) $coach->id) {
            abort(403);
        }

        // Everyone losing their place, so families can be told and their fees returned.
        $ids = ($booking->group_session_id ? Booking::query()->where('group_session_id', $booking->group_session_id) : Booking::query()->whereKey($booking->id))
            ->where('status', '!=', 'cancelled')
            ->pluck('id');

        DB::transaction(function () use ($booking) {
            if ($booking->group_session_id) {
                $group = $booking->groupSession;
                if ($group) {
                    $group->activeBookings()->update(['status' => 'cancelled']);
                    $group->update(['status' => 'cancelled']);
                    $group->joinRequests()->where('status', 'pending')->update(['status' => 'declined']);
                }
                $this->releaseRequestPlace($booking, true);
            } else {
                $booking->update(['status' => 'cancelled']);
                $this->releaseRequestPlace($booking, true);
            }
        });

        $cancelled = Booking::query()->whereIn('id', $ids)->get();

        return ['cancelled' => $cancelled->all(), 'refunds' => $this->refundFeesAfterCoachCancel($cancelled)];
    }

    public function acceptGroupJoinRequest(Coach $coach, GroupJoinRequest $join): Booking
    {
        $group = $join->groupSession;
        if (! $group || (int) $group->coach_id !== (int) $coach->id) {
            abort(403);
        }

        if ($join->status !== 'pending') {
            throw ValidationException::withMessages([
                'join' => 'That join request is no longer pending.',
            ]);
        }

        if (! $group->isJoinable()) {
            throw ValidationException::withMessages([
                'join' => 'This group session is full.',
            ]);
        }

        return DB::transaction(function () use ($coach, $group, $join) {
            $booking = $this->addPlayerToGroup($coach, $group, [
                'athlete_id' => $join->athlete_id,
                'player_name' => $join->displayName(),
            ], true);

            $join->update(['status' => 'accepted']);

            return $booking;
        });
    }

    public function declineGroupJoinRequest(Coach $coach, GroupJoinRequest $join): void
    {
        $group = $join->groupSession;
        if (! $group || (int) $group->coach_id !== (int) $coach->id) {
            abort(403);
        }

        $join->update(['status' => 'declined']);
    }

    public function syncMissingForCoach(Coach $coach): int
    {
        $sessions = SessionRequest::query()
            ->where('host_coach_id', $coach->id)
            ->whereIn('status', ['hosted', 'awaiting_deposit', 'confirmed'])
            ->whereDoesntHave('bookings')
            ->with(['players', 'requester'])
            ->get();

        foreach ($sessions as $session) {
            $this->createFromAcceptedSession($session, $coach);
        }

        return $sessions->count();
    }

    private function assertAthleteAndPersonalClear(
        ?int $athleteId,
        string $date,
        string $time,
        int $duration,
        int $coachId,
        ?int $ignoreRequestId = null,
        array $ignoreBookingIds = [],
    ): void {
        if ($athleteId) {
            $conflict = SessionRequest::schedulingConflictMessage(
                $athleteId,
                $date,
                $time,
                $coachId,
                $ignoreRequestId,
                $duration,
                'coach',
                $ignoreBookingIds
            );
            if ($conflict) {
                $lower = strtolower($conflict);
                // Only the player's own clashes block here. "You already have a session…"
                // is the coach's calendar, which the double-book prompt handles.
                $isAthleteConflict = str_contains($lower, 'player');
                if ($isAthleteConflict) {
                    throw ValidationException::withMessages(['time' => $conflict]);
                }
            }
        }

        if (SessionRequest::coachHasPersonalBlockAt($coachId, $date, $time, $duration)) {
            throw ValidationException::withMessages([
                'time' => 'That time overlaps personal time on your calendar. Pick another slot.',
            ]);
        }
    }

    /**
     * @param  list<int>  $ignoreBookingIds
     */
    public function coachHasExclusiveOverlap(
        int $coachId,
        string $date,
        string $time,
        int $duration,
        array $ignoreBookingIds = [],
        ?int $ignoreGroupId = null,
    ): bool {
        $bookings = Booking::query()
            ->where('coach_id', $coachId)
            ->whereDate('session_date', $date)
            ->where('status', '!=', 'cancelled')
            ->when($ignoreBookingIds !== [], fn ($q) => $q->whereNotIn('id', $ignoreBookingIds))
            ->get(['id', 'session_time', 'duration_minutes', 'group_session_id']);

        // Coach's buffer: the new session (padded on both sides) must not touch another one.
        $buffer = max(0, (int) (Coach::query()->whereKey($coachId)->value('buffer_minutes') ?? 0));
        $paddedStart = Carbon::parse($date.' '.substr($time, 0, 5))->subMinutes($buffer)->format('H:i');

        foreach ($bookings as $booking) {
            if ($ignoreGroupId && (int) $booking->group_session_id === (int) $ignoreGroupId) {
                continue;
            }

            // Joinable group sessions don't count as exclusive conflicts for double-book warnings
            // when moving onto their slot — coach double-book still warns on any overlap.
            if (! SessionRequest::timesOverlap(
                $paddedStart,
                $duration + (2 * $buffer),
                $booking->session_time,
                (int) ($booking->duration_minutes ?: 60)
            )) {
                continue;
            }

            return true;
        }

        return false;
    }
}
