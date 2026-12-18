<?php

namespace App\Http\Controllers\Coach;

use App\Http\Controllers\Controller;
use App\Models\Booking;
use App\Models\Coach;
use App\Models\CoachAvailabilitySlot;
use App\Models\CoachPlayerNote;
use App\Models\CoachTimeBlock;
use App\Models\Location;
use App\Models\Town;
use App\Models\SessionRequest;
use App\Models\SharedVideo;
use App\Models\SessionReport;
use App\Models\User;
use App\Services\AppMailer;
use App\Services\SessionBookingService;
use App\Services\OllamaReportService;
use App\Services\TrainingNearYouService;
use App\Services\VideoCompressionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use App\Rules\PhoneNumber;
use App\Support\CoachLocation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CoachController extends Controller
{
    /** Calendar spans 4:00 AM – 9:00 PM in 15-minute rows (matches admin-schedule.css). */
    private const CAL_START_HOUR = 4;

    private const CAL_END_HOUR = 21;

    public const CAL_SLOT_MINUTES = 15;

    /**
     * Grid rows for an event: starts on its exact 15-minute row and spans its real length.
     *
     * @return array{0:int,1:int} [gridStart, gridEnd]
     */
    private function calendarRows(int $hours, int $minutes, int $duration): array
    {
        $rows = (self::CAL_END_HOUR - self::CAL_START_HOUR) * (60 / self::CAL_SLOT_MINUTES);
        $offset = ($hours * 60 + $minutes) - (self::CAL_START_HOUR * 60);
        $start = max(1, (int) floor($offset / self::CAL_SLOT_MINUTES) + 1);
        $span = max(1, (int) ceil(max(self::CAL_SLOT_MINUTES, $duration) / self::CAL_SLOT_MINUTES));

        return [$start, min($rows + 1, $start + $span)];
    }

    /**
     * Pack overlapping day events into side-by-side lanes (Google Calendar style).
     *
     * @param  list<array<string, mixed>>  $events
     * @return list<array<string, mixed>>
     */
    private function assignCalendarLanes(array $events): array
    {
        $byDay = [];
        foreach ($events as $index => $event) {
            $day = (int) ($event['day'] ?? 0);
            $byDay[$day][] = $index;
        }

        foreach ($byDay as $indexes) {
            usort($indexes, function (int $a, int $b) use ($events) {
                $startCmp = ((int) ($events[$a]['gridStart'] ?? 1)) <=> ((int) ($events[$b]['gridStart'] ?? 1));
                if ($startCmp !== 0) {
                    return $startCmp;
                }

                return ((int) ($events[$b]['gridEnd'] ?? 1)) <=> ((int) ($events[$a]['gridEnd'] ?? 1));
            });

            $laneEnds = [];
            foreach ($indexes as $index) {
                $start = (int) ($events[$index]['gridStart'] ?? 1);
                $end = (int) ($events[$index]['gridEnd'] ?? ($start + 1));
                $lane = 0;
                while (isset($laneEnds[$lane]) && $laneEnds[$lane] > $start) {
                    $lane++;
                }
                $events[$index]['lane'] = $lane;
                $laneEnds[$lane] = $end;
            }

            foreach ($indexes as $index) {
                $start = (int) ($events[$index]['gridStart'] ?? 1);
                $end = (int) ($events[$index]['gridEnd'] ?? ($start + 1));
                $maxLane = (int) ($events[$index]['lane'] ?? 0);
                foreach ($indexes as $otherIndex) {
                    $otherStart = (int) ($events[$otherIndex]['gridStart'] ?? 1);
                    $otherEnd = (int) ($events[$otherIndex]['gridEnd'] ?? ($otherStart + 1));
                    if ($otherStart < $end && $otherEnd > $start) {
                        $maxLane = max($maxLane, (int) ($events[$otherIndex]['lane'] ?? 0));
                    }
                }
                $events[$index]['laneCount'] = $maxLane + 1;
            }
        }

        return $events;
    }

    public function schedule(Request $request): View
    {
        $coach = $this->currentCoach();
        Cache::remember('coach.'.$coach->id.'.sync_missing_bookings', 300, function () use ($coach) {
            app(SessionBookingService::class)->syncMissingForCoach($coach);

            return true;
        });

        $viewMode = in_array($request->query('view'), ['day', 'week', 'month'], true)
            ? $request->query('view')
            : 'week';

        $focusDate = $this->resolveFocusDate($request->query('date') ?? $request->query('week'));
        $weekStart = $focusDate->copy()->startOfWeek(Carbon::MONDAY);
        $monthStart = $focusDate->copy()->startOfMonth();

        if ($viewMode === 'week' && ! $request->filled('date') && ! $request->filled('week')) {
            $weekStart = $this->preferWeekWithSessions($coach, $weekStart);
            $focusDate = $weekStart->copy();
        }

        $rangeStart = match ($viewMode) {
            'day' => $focusDate->copy()->startOfDay(),
            'month' => $monthStart->copy()->startOfWeek(Carbon::MONDAY),
            default => $weekStart->copy(),
        };
        $rangeEnd = match ($viewMode) {
            'day' => $focusDate->copy()->endOfDay(),
            'month' => $monthStart->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY),
            default => $weekStart->copy()->addDays(6)->endOfDay(),
        };

        $bookings = Booking::query()
            ->forCoach($coach->id)
            ->confirmed()
            ->whereDate('session_date', '>=', $rangeStart->toDateString())
            ->whereDate('session_date', '<=', $rangeEnd->toDateString())
            ->with(['athlete', 'location', 'groupSession'])
            ->orderBy('session_date')
            ->orderBy('session_time')
            ->get();

        $pendingJoins = \App\Models\GroupJoinRequest::query()
            ->where('status', 'pending')
            ->whereHas('groupSession', fn ($q) => $q->where('coach_id', $coach->id))
            ->with(['athlete', 'groupSession'])
            ->latest()
            ->limit(20)
            ->get();

        $timeBlocks = CoachTimeBlock::query()
            ->where('coach_id', $coach->id)
            ->whereDate('block_date', '>=', $rangeStart->toDateString())
            ->whereDate('block_date', '<=', $rangeEnd->toDateString())
            ->orderBy('block_date')
            ->orderBy('start_time')
            ->get();

        $gridOrigin = $viewMode === 'day'
            ? $focusDate->copy()->startOfDay()
            : $weekStart->copy();

        $sessions = $this->mapBookingsToCalendar($bookings, $gridOrigin);
        $personalEvents = $this->mapTimeBlocksToCalendar($timeBlocks, $gridOrigin);
        $calendarEvents = $this->assignCalendarLanes(
            collect($sessions)->merge($personalEvents)->values()->all()
        );

        $uniquePlayers = $bookings->map(fn (Booking $b) => $b->athlete_id ?: Str::lower($b->displayName()))->unique()->count();
        $hours = round($bookings->sum(fn (Booking $b) => ($b->duration_minutes ?? 60) / 60), 1);

        $upcomingTotal = Booking::query()
            ->forCoach($coach->id)
            ->confirmed()
            ->upcoming()
            ->count();

        // Admin parks first, then the venues this coach entered.
        $locations = Location::query()
            ->usableBy($coach)
            ->orderByRaw('coach_id is not null')
            ->orderBy('name')
            ->get(['id', 'name', 'area', 'coach_id']);

        $availability = $coach->availabilitySlots()
            ->with('location')
            ->orderBy('day_of_week')
            ->orderBy('start_time')
            ->get();

        $workingHoursByDow = $availability
            ->groupBy(fn ($slot) => (int) $slot->day_of_week)
            ->map(fn ($group) => $group->map(fn ($slot) => [
                'start' => Carbon::parse($slot->start_time)->format('H:i'),
                'end' => Carbon::parse($slot->end_time)->format('H:i'),
                'location_id' => (int) $slot->location_id,
            ])->values()->all())
            ->all();

        $roster = Cache::remember(
            'coach.'.$coach->id.'.roster',
            120,
            fn () => $this->rosterFromBookings($coach)->values()
        );

        $monthCells = $viewMode === 'month'
            ? $this->monthCells($monthStart, $bookings, $timeBlocks)
            : [];

        return view('coach.schedule', [
            'coach' => $coach,
            'viewMode' => $viewMode,
            'focusDate' => $focusDate->toDateString(),
            'focusLabel' => match ($viewMode) {
                'day' => $focusDate->format('l, M j, Y'),
                'month' => $monthStart->format('F Y'),
                default => $weekStart->format('M j').' – '.$weekStart->copy()->addDays(6)->format('M j, Y'),
            },
            'weekLabel' => $weekStart->format('M j').' – '.$weekStart->copy()->addDays(6)->format('M j, Y'),
            'weekStart' => $weekStart->toDateString(),
            'prevLink' => match ($viewMode) {
                'day' => route('coach.schedule', ['view' => 'day', 'date' => $focusDate->copy()->subDay()->toDateString()]),
                'month' => route('coach.schedule', ['view' => 'month', 'date' => $monthStart->copy()->subMonth()->startOfMonth()->toDateString()]),
                default => route('coach.schedule', ['view' => 'week', 'week' => $weekStart->copy()->subWeek()->toDateString()]),
            },
            'nextLink' => match ($viewMode) {
                'day' => route('coach.schedule', ['view' => 'day', 'date' => $focusDate->copy()->addDay()->toDateString()]),
                'month' => route('coach.schedule', ['view' => 'month', 'date' => $monthStart->copy()->addMonth()->startOfMonth()->toDateString()]),
                default => route('coach.schedule', ['view' => 'week', 'week' => $weekStart->copy()->addWeek()->toDateString()]),
            },
            'todayLink' => route('coach.schedule', ['view' => $viewMode, 'date' => now()->toDateString()]),
            'hours' => range(self::CAL_START_HOUR, self::CAL_END_HOUR - 1),
            'days' => $viewMode === 'day'
                ? $this->calendarDays($focusDate->copy()->startOfDay(), 1)
                : $this->calendarDays($weekStart, 7),
            'sessions' => $calendarEvents,
            'bookingsOnly' => $sessions,
            'upcomingTotal' => $upcomingTotal,
            'locations' => $locations,
            'availability' => $availability,
            'workingHoursByDow' => $workingHoursByDow,
            'workingHoursJson' => $workingHoursByDow,
            'roster' => $roster,
            'monthCells' => $monthCells,
            'monthStart' => $monthStart->toDateString(),
            'calStartHour' => self::CAL_START_HOUR,
            'calSlotMinutes' => self::CAL_SLOT_MINUTES,
            'sessionTypes' => [
                'Private 1-on-1',
                'Small Group',
                'Group',
                'Assessment',
                'Team Training',
                'Camp',
            ],
            'pendingJoins' => $pendingJoins,
            'openManageId' => $request->integer('manage') ?: null,
            'summary' => [
                ['label' => 'Sessions', 'value' => (string) $bookings->count(), 'note' => $viewMode === 'month' ? 'This month' : ($viewMode === 'day' ? 'This day' : 'Booked this week')],
                ['label' => 'Players', 'value' => (string) $uniquePlayers, 'note' => 'Across sessions'],
                ['label' => 'Hours', 'value' => (string) $hours, 'note' => 'On the field'],
            ],
        ]);
    }

    public function storeTimeBlock(Request $request): RedirectResponse
    {
        $coach = $this->currentCoach();

        $data = $request->validate([
            'title' => ['nullable', 'string', 'max:160'],
            'block_date' => ['required', 'date'],
            'all_day' => ['nullable', 'boolean'],
            'end_date' => ['nullable', 'date', 'after_or_equal:block_date'],
            'start_time' => ['exclude_if:all_day,1', 'required', 'date_format:H:i'],
            'end_time' => ['exclude_if:all_day,1', 'required', 'date_format:H:i', 'after:start_time'],
            'view' => ['nullable', Rule::in(['day', 'week', 'month'])],
            'week' => ['nullable', 'date'],
            'date' => ['nullable', 'date'],
        ]);

        // Whole-day blocks can span several days (vacation, tournament weekend).
        $allDay = $request->boolean('all_day');
        $first = Carbon::parse($data['block_date'])->startOfDay();
        $last = $allDay && ! empty($data['end_date']) ? Carbon::parse($data['end_date'])->startOfDay() : $first->copy();
        if ($first->diffInDays($last) > 62) {
            return back()->withInput()->withErrors(['end_date' => 'Block up to about two months at a time.']);
        }

        for ($day = $first->copy(); $day->lte($last); $day->addDay()) {
            $coach->timeBlocks()->create([
                'title' => trim((string) ($data['title'] ?? '')) ?: ($allDay ? 'Unavailable' : 'Personal time'),
                'block_date' => $day->toDateString(),
                'start_time' => $allDay ? '00:00' : $data['start_time'],
                'end_time' => $allDay ? '23:59' : $data['end_time'],
                'type' => 'personal',
            ]);
        }

        $coach->forceFill(['last_active_at' => now()])->save();

        return redirect()
            ->route('coach.schedule', array_filter([
                'view' => $data['view'] ?? 'week',
                'week' => $data['week'] ?? null,
                'date' => $data['date'] ?? $data['block_date'],
            ]))
            ->with('success', 'Personal time blocked on your calendar.');
    }

    public function destroyTimeBlock(Request $request, int $block): RedirectResponse
    {
        $coach = $this->currentCoach();
        $row = $coach->timeBlocks()->whereKey($block)->firstOrFail();
        $date = $row->block_date?->toDateString();
        $row->delete();

        return redirect()
            ->route('coach.schedule', array_filter([
                'view' => $request->input('view', $request->query('view', 'week')),
                'week' => $request->input('week', $request->query('week')),
                'date' => $request->input('date', $date),
            ]))
            ->with('success', 'Personal time removed.');
    }

    public function storeSession(Request $request): RedirectResponse
    {
        $coach = $this->currentCoach();

        $data = $request->validate([
            'athlete_id' => ['nullable', 'integer', 'exists:users,id'],
            'player_name' => ['nullable', 'string', 'max:120'],
            'session_date' => ['required', 'date', 'after_or_equal:today'],
            'session_time' => ['required', 'date_format:H:i'],
            'duration_minutes' => ['nullable', 'integer', 'min:30', 'max:180'],
            'location_id' => ['required', 'integer', 'exists:locations,id'],
            'session_type' => ['required', 'string', 'max:160'],
            'week' => ['nullable', 'date'],
        ]);

        if (empty($data['athlete_id']) && blank($data['player_name'] ?? null)) {
            return redirect()
                ->route('coach.schedule', array_filter([
                    'view' => $request->input('view', 'week'),
                    'week' => $data['week'] ?? $request->query('week'),
                    'date' => $data['session_date'] ?? $request->query('date'),
                    'book' => 1,
                ]))
                ->withErrors(['player_name' => 'Choose a roster player or enter a client name.'])
                ->withInput();
        }

        try {
            $booking = app(SessionBookingService::class)->createCoachBooking($coach, [
                'athlete_id' => $data['athlete_id'] ?? null,
                'player_name' => $data['player_name'] ?? null,
                'date' => $data['session_date'],
                'time' => $data['session_time'],
                'location_id' => $data['location_id'],
                'duration_minutes' => $data['duration_minutes'] ?? 60,
                'session_type' => $data['session_type'],
            ]);
        } catch (ValidationException $e) {
            return redirect()
                ->route('coach.schedule', array_filter([
                    'view' => $request->input('view', 'week'),
                    'week' => $data['week'] ?? $request->query('week'),
                    'date' => $data['session_date'] ?? $request->query('date'),
                    'book' => 1,
                ]))
                ->withErrors($e->errors())
                ->withInput();
        }

        $coach->forceFill(['last_active_at' => now()])->save();

        $bookingDate = optional($booking->session_date)->toDateString();

        return redirect()
            ->route('coach.schedule', array_filter([
                'view' => $request->input('view', 'week'),
                'week' => $data['week'] ?? optional($booking->session_date)->copy()->startOfWeek(Carbon::MONDAY)->toDateString(),
                'date' => $bookingDate,
            ]))
            ->with('success', $booking->displayName().' was booked for '.$booking->whenLabel().'.');
    }

    public function storeAvailability(Request $request): RedirectResponse
    {
        $coach = $this->currentCoach();
        CoachLocation::resolve($request, $coach);

        $data = $request->validate([
            'location_id' => ['required', 'integer', CoachLocation::rule($coach)],
            'days' => ['required', 'array', 'min:1'],
            'days.*' => ['integer', 'min:0', 'max:6', 'distinct'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'duration_minutes' => ['nullable', 'integer', 'min:30', 'max:180'],
        ]);

        $duration = (int) ($data['duration_minutes'] ?? 60);
        $created = 0;

        foreach (array_unique(array_map('intval', $data['days'])) as $day) {
            $coach->availabilitySlots()->create([
                'location_id' => $data['location_id'],
                'day_of_week' => $day,
                'start_time' => $data['start_time'],
                'end_time' => $data['end_time'],
                'duration_minutes' => $duration,
                'is_active' => true,
            ]);
            $created++;
        }

        $coach->forceFill(['last_active_at' => now()])->save();

        $label = $created === 1
            ? 'Working hours added for 1 day.'
            : "Working hours added for {$created} days.";

        return redirect()
            ->route('coach.schedule', array_filter([
                'week' => $request->query('week') ?: $request->input('week'),
                'view' => $request->input('view'),
                'date' => $request->input('date'),
                'availability' => 1,
            ]))
            ->with('success', $label);
    }

    public function destroyAvailability(Request $request, int $slot): RedirectResponse
    {
        $coach = $this->currentCoach();
        $block = $coach->availabilitySlots()->whereKey($slot)->firstOrFail();
        $block->delete();

        return redirect()
            ->route('coach.schedule', array_filter([
                'week' => $request->query('week') ?: $request->input('week'),
                'availability' => 1,
            ]))
            ->with('success', 'Availability block removed.');
    }

    public function updateAvailability(Request $request, int $slot): RedirectResponse
    {
        $coach = $this->currentCoach();
        $block = $coach->availabilitySlots()->whereKey($slot)->firstOrFail();
        CoachLocation::resolve($request, $coach);

        $data = $request->validate([
            'location_id' => ['required', 'integer', CoachLocation::rule($coach)],
            'day_of_week' => ['required', 'integer', 'min:0', 'max:6'],
            'start_time' => ['required', 'date_format:H:i'],
            'end_time' => ['required', 'date_format:H:i', 'after:start_time'],
            'duration_minutes' => ['nullable', 'integer', 'min:30', 'max:180'],
        ]);

        $block->update([
            'location_id' => $data['location_id'],
            'day_of_week' => (int) $data['day_of_week'],
            'start_time' => $data['start_time'],
            'end_time' => $data['end_time'],
            'duration_minutes' => (int) ($data['duration_minutes'] ?? 60),
        ]);

        $coach->forceFill(['last_active_at' => now()])->save();

        return redirect()
            ->route('coach.schedule', array_filter([
                'week' => $request->query('week') ?: $request->input('week'),
                'availability' => 1,
            ]))
            ->with('success', 'Availability block updated.');
    }

    public function dashboard(): View
    {
        $coach = $this->currentCoach();
        Cache::remember('coach.'.$coach->id.'.sync_missing_bookings', 300, function () use ($coach) {
            app(SessionBookingService::class)->syncMissingForCoach($coach);

            return true;
        });
        $today = Carbon::today();
        $weekStart = $today->copy()->startOfWeek(Carbon::MONDAY);

        $players = $this->rosterFromBookings($coach);

        $todayBookings = Booking::query()
            ->forCoach($coach->id)
            ->confirmed()
            ->whereDate('session_date', $today)
            ->with(['athlete', 'location', 'groupSession'])
            ->orderBy('session_time')
            ->get();

        $upcomingBookings = Booking::query()
            ->forCoach($coach->id)
            ->confirmed()
            ->upcoming()
            ->with(['athlete', 'location', 'groupSession'])
            ->orderBy('session_date')
            ->orderBy('session_time')
            ->limit(8)
            ->get();

        $weekCount = Booking::query()
            ->forCoach($coach->id)
            ->confirmed()
            ->inWeek($weekStart)
            ->count();

        $weekHours = round(
            Booking::query()
                ->forCoach($coach->id)
                ->confirmed()
                ->inWeek($weekStart)
                ->get(['duration_minutes'])
                ->sum(fn (Booking $b) => ($b->duration_minutes ?? 60) / 60),
            1
        );

        $pendingJoins = \App\Models\GroupJoinRequest::query()
            ->where('status', 'pending')
            ->whereHas('groupSession', fn ($q) => $q->where('coach_id', $coach->id))
            ->with(['athlete', 'groupSession.location'])
            ->latest()
            ->limit(8)
            ->get();

        $openGroups = \App\Models\CoachGroupSession::query()
            ->where('coach_id', $coach->id)
            ->whereIn('status', ['open', 'full'])
            ->whereDate('session_date', '>=', $today->toDateString())
            ->with('location')
            ->orderBy('session_date')
            ->orderBy('session_time')
            ->limit(8)
            ->get()
            ->each(fn ($group) => $group->is_public && $group->ensureShareToken());

        SessionRequest::expireStale();
        $pendingRequestCount = SessionRequest::query()
            ->where('status', 'open')
            ->visibleToCoach($coach)
            ->count();

        $openOpportunities = app(TrainingNearYouService::class)
            ->coachOpportunities($coach, 20, 5);

        return view('coach.dashboard', [
            'coach' => $coach,
            'players' => $players->take(6)->values()->all(),
            'today' => $todayBookings->map(fn (Booking $b) => [
                'time' => $b->session_time
                    ? Carbon::parse($b->session_time)->format('g:i A')
                    : '',
                'name' => $b->displayName(),
                'type' => $b->session_type ?? 'Session',
                'tone' => $b->tone(),
            ])->all(),
            'upcomingSessions' => $upcomingBookings->map(fn (Booking $b) => [
                'id' => $b->id,
                'when' => $b->whenLabel(),
                'name' => $b->displayName(),
                'type' => $b->session_type ?? 'Session',
                'location' => $b->location?->name,
                'is_group' => (bool) $b->group_session_id,
                'is_public' => (bool) ($b->groupSession?->is_public ?? false),
            ])->all(),
            'pendingJoins' => $pendingJoins,
            'openGroups' => $openGroups,
            'openOpportunities' => $openOpportunities,
            'pendingRequestCount' => $pendingRequestCount,
            'weekSessionCount' => $weekCount,
            'weekHours' => $weekHours,
            'todayLabel' => $today->format('l'),
        ]);
    }

    public function playerOverview(Request $request): View
    {
        $coach = $this->currentCoach();
        $allPlayers = $this->rosterFromBookings($coach)->values();
        $search = trim((string) $request->query('q', ''));
        $status = (string) $request->query('status', '');
        $roster = $allPlayers;

        if ($search !== '') {
            $needle = Str::lower($search);
            $roster = $roster->filter(function (array $player) use ($needle) {
                return str_contains(Str::lower($player['name'] ?? ''), $needle)
                    || str_contains(Str::lower($player['focus'] ?? ''), $needle);
            })->values();
        }

        if ($status === 'report-due') {
            $roster = $roster->where('reportDue', true)->values();
        } elseif ($status === 'on-track') {
            $roster = $roster->where('reportDue', false)->values();
        }

        $perPage = 15;
        $page = max(1, (int) $request->query('page', 1));
        $players = new LengthAwarePaginator(
            $roster->forPage($page, $perPage)->values(),
            $roster->count(),
            $perPage,
            $page,
            [
                'path' => $request->url(),
                'query' => $request->query(),
            ]
        );

        return view('coach.player-overview', [
            'players' => $players,
            'totalPlayers' => $allPlayers->count(),
            'reportsDueTotal' => $allPlayers->where('reportDue', true)->count(),
            'filters' => [
                'q' => $search,
                'status' => $status,
            ],
        ]);
    }

    public function playerShow(Request $request, string $player): View
    {
        $coach = $this->currentCoach();
        $profile = $this->resolvePlayerProfile($coach, $player);

        if (! $profile) {
            abort(404);
        }

        $history = $this->playerBookings($coach, $profile)->map(fn (Booking $b) => [
            'date' => $b->session_date?->format('M j, Y') ?? '',
            'type' => ($b->session_type ?? 'Session').' · '.($b->duration_minutes ?? 60).' min',
            'focus' => $b->session_type ?? 'General',
            'rating' => 0,
            'summary' => $b->location?->name
                ? 'At '.$b->location->name
                : 'Scheduled session',
        ])->all();

        $videos = SharedVideo::query()
            ->with('coach.user')
            ->where('coach_id', $coach->id)
            ->forPlayerProfile($profile)
            ->orderByDesc('created_at')
            ->get()
            ->map->toDisplayArray()
            ->all();

        $reports = SessionReport::query()
            ->where('coach_id', $coach->id)
            ->where(fn ($q) => $this->whereSamePlayer($q, $profile))
            ->orderByDesc('created_at')
            ->limit(20)
            ->get()
            ->map->toDisplayArray()
            ->all();

        $notes = CoachPlayerNote::query()
            ->where('coach_id', $coach->id)
            ->where(fn ($q) => $this->whereSamePlayer($q, $profile))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->limit(100)
            ->get()
            ->map(fn (CoachPlayerNote $note) => [
                'id' => $note->id,
                'author' => $coach->display_name ?: 'You',
                'date' => $note->created_at?->format('M j, Y · g:i A') ?? '',
                'edited' => $note->updated_at && $note->created_at && $note->updated_at->gt($note->created_at),
                'text' => $note->body,
            ])
            ->all();

        $tabs = ['overview', 'history', 'goals', 'videos', 'notes'];
        $activeTab = (string) $request->query('tab', '');
        if (! in_array($activeTab, $tabs, true)) {
            $activeTab = match (true) {
                (bool) session('open_videos_tab', false) => 'videos',
                (bool) session('open_goals_tab', false) => 'goals',
                (bool) session('errors')?->getBag('note')->any() => 'notes',
                default => 'overview',
            };
        }

        return view('coach.player-show', [
            'player' => $profile,
            'skills' => [],
            'sessions' => $history,
            'goals' => [],
            'notes' => $notes,
            'videos' => $videos,
            'reports' => $reports,
            'activeTab' => $activeTab,
        ]);
    }

    public function storeVideo(Request $request, string $player): RedirectResponse|JsonResponse
    {
        $coach = $this->currentCoach();
        $profile = $this->resolvePlayerProfile($coach, $player);

        if (! $profile) {
            abort(404);
        }

        $maxKb = (int) config('coachnow.max_video_upload_kb', 102400);

        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'],
            'source_type' => ['required', Rule::in(['url', 'upload'])],
            'url' => ['nullable', 'required_if:source_type,url', 'url', 'max:500'],
            'video' => [
                'nullable',
                'required_if:source_type,upload',
                'file',
                'mimetypes:video/mp4,video/quicktime,video/webm,video/x-msvideo,video/x-matroska',
                'max:'.$maxKb,
            ],
            'thumbnail' => ['nullable', 'file', 'image', 'max:4096'],
            'description' => ['nullable', 'string', 'max:255'],
            'duration_label' => ['nullable', 'string', 'max:40'],
            'skill_tag' => ['nullable', 'string', 'max:80'],
        ]);

        $payload = [
            'coach_id' => $coach->id,
            'athlete_id' => $profile['athlete_id'] ?? null,
            'athlete_name' => $profile['name'] ?? null,
            'title' => $data['title'],
            'description' => $data['description'] ?? null,
            'duration_label' => $data['duration_label'] ?? null,
            'skill_tag' => $data['skill_tag'] ?? null,
            'source' => $data['source_type'],
            'url' => null,
            'file_path' => null,
            'thumbnail_path' => null,
            'disk' => null,
            'original_bytes' => null,
            'stored_bytes' => null,
            'is_compressed' => false,
        ];

        $status = 'Video shared with '.$profile['name'].'.';

        try {
            if ($data['source_type'] === 'upload') {
                $compressor = app(VideoCompressionService::class);
                $stored = $compressor->storeCompressed($request->file('video'));

                if (! Storage::disk($stored['disk'])->exists($stored['path'])) {
                    throw ValidationException::withMessages([
                        'video' => 'Upload finished but the video file could not be found on the server. Please try again.',
                    ]);
                }

                $payload['file_path'] = $stored['path'];
                $payload['thumbnail_path'] = $stored['thumbnail_path'] ?? null;
                $payload['disk'] = $stored['disk'];
                $payload['original_bytes'] = $stored['original_bytes'];
                $payload['stored_bytes'] = $stored['stored_bytes'];
                $payload['is_compressed'] = $stored['is_compressed'];

                if (! $payload['thumbnail_path'] && $request->hasFile('thumbnail')) {
                    $payload['thumbnail_path'] = $compressor->storeThumbnailImage($request->file('thumbnail'));
                }

                $status = $stored['is_compressed']
                    ? 'Video uploaded, compressed, and shared with '.$profile['name'].'.'
                    : 'Video uploaded and shared with '.$profile['name'].'. Compression skipped (FFmpeg not found).';
            } else {
                $payload['url'] = $data['url'];
            }

            $video = SharedVideo::query()->create($payload);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            report($e);

            if ($request->expectsJson()) {
                return response()->json([
                    'message' => $e->getMessage() ?: 'Could not share this video. Please try again.',
                ], 422);
            }

            return redirect()
                ->back()
                ->withInput()
                ->withErrors(['video' => $e->getMessage() ?: 'Could not share this video. Please try again.'])
                ->with('open_videos_tab', true);
        }

        $redirect = route('coach.players.show', ['player' => $profile['slug'], 'tab' => 'videos']);

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $status,
                'redirect' => $redirect,
                'video' => $video->fresh('coach.user')->toDisplayArray(),
            ]);
        }

        return redirect()
            ->to($redirect)
            ->with('status', $status)
            ->with('open_videos_tab', true);
    }

    public function destroyVideo(string $player, SharedVideo $video): RedirectResponse
    {
        $coach = $this->currentCoach();
        $profile = $this->resolvePlayerProfile($coach, $player);

        if (! $profile || $video->coach_id !== $coach->id) {
            abort(404);
        }

        $belongsToPlayer = (! empty($profile['athlete_id']) && (int) $video->athlete_id === (int) $profile['athlete_id'])
            || (
                empty($video->athlete_id)
                && Str::lower((string) $video->athlete_name) === Str::lower((string) ($profile['name'] ?? ''))
            );

        if (! $belongsToPlayer) {
            abort(404);
        }

        app(VideoCompressionService::class)->deleteStored($video->file_path, $video->disk);
        app(VideoCompressionService::class)->deleteStored($video->thumbnail_path, $video->disk);
        $video->delete();

        return redirect()
            ->route('coach.players.show', ['player' => $profile['slug'], 'tab' => 'videos'])
            ->with('status', 'Video removed.')
            ->with('open_videos_tab', true);
    }

    public function addReport(Request $request): View
    {
        $coach = $this->currentCoach();
        $roster = $this->rosterFromBookings($coach)->values();
        $requestedSlug = trim((string) $request->query('player', ''));
        $profile = $requestedSlug !== ''
            ? $this->resolvePlayerProfile($coach, $requestedSlug)
            : null;
        $profile = $profile ?: $roster->first();

        $ollama = app(OllamaReportService::class);

        return view('coach.add-report', [
            'player' => $profile ?: [
                'slug' => null,
                'name' => 'Select a player',
                'age' => '—',
                'sport' => '—',
            ],
            'roster' => $roster->all(),
            'ollamaReady' => $ollama->isReady(),
            'generateUrl' => route('coach.add-report.generate'),
            'storeUrl' => route('coach.add-report.store'),
        ]);
    }

    public function generateReport(Request $request): JsonResponse
    {
        $coach = $this->currentCoach();

        $data = $request->validate([
            'keywords' => ['nullable', 'string', 'max:255'],
            'wins' => ['required', 'string', 'max:2000'],
            'work_ons' => ['required', 'string', 'max:2000'],
            'focus_hint' => ['nullable', 'string', 'max:1000'],
            'player' => ['nullable', 'string', 'max:120'],
        ]);

        $profile = ! empty($data['player'])
            ? $this->resolvePlayerProfile($coach, $data['player'])
            : null;

        $keywords = trim((string) ($data['keywords'] ?? ''));
        if ($keywords === '') {
            $keywords = 'session review';
        }

        try {
            $draft = app(OllamaReportService::class)->generate($keywords, [
                'player_name' => $profile['name'] ?? 'the player',
                'sport' => $profile['sport'] ?? ($coach->sport ?: 'soccer'),
                'age' => $profile['age'] ?? '',
                'wins' => $data['wins'],
                'work_ons' => $data['work_ons'],
                'focus_hint' => $data['focus_hint'] ?? '',
                'coach_philosophy' => $coach->coaching_philosophy ?? '',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => $e->getMessage() ?: 'Could not generate the report right now.',
            ], 422);
        }

        return response()->json([
            'message' => in_array(($draft['source'] ?? ''), ['ollama', 'cloud'], true)
                ? 'AI draft ready — review and edit before saving.'
                : 'Draft ready — review and edit before saving.',
            'report' => [
                'title' => $draft['title'],
                'summary' => $draft['summary'],
                'focus' => $draft['focus'],
                'went_well' => $draft['went_well'],
                'needs_work' => $draft['needs_work'],
                'home' => $draft['home'],
                'videos' => $draft['videos'],
                'source' => $draft['source'] ?? 'fallback',
                'warning' => $draft['warning'] ?? null,
                'coach_notes_wins' => $data['wins'],
                'coach_notes_work_ons' => $data['work_ons'],
            ],
        ]);
    }

    public function storeReport(Request $request): RedirectResponse
    {
        $coach = $this->currentCoach();

        $data = $request->validate([
            'player' => ['required', 'string', 'max:120'],
            'keywords' => ['nullable', 'string', 'max:255'],
            'skill_statuses' => ['nullable', 'string', 'max:2000'],
            'coach_notes_wins' => ['nullable', 'string', 'max:2000'],
            'coach_notes_work_ons' => ['nullable', 'string', 'max:2000'],
            'focus' => ['required', 'string', 'max:5000'],
            'went_well' => ['required', 'string', 'max:5000'],
            'needs_work' => ['required', 'string', 'max:5000'],
            'home_plan' => ['required', 'string', 'max:5000'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'recommended_videos' => ['nullable', 'string', 'max:4000'],
            'ai_source' => ['nullable', 'string', 'max:40'],
            'share' => ['nullable', 'boolean'],
        ]);

        $profile = $this->resolvePlayerProfile($coach, $data['player']);
        if (! $profile) {
            return redirect()
                ->route('coach.add-report')
                ->withInput()
                ->withErrors(['player' => 'Select a player from your roster before saving.']);
        }

        $videos = $this->reportVideos($data['recommended_videos'] ?? null);
        $share = $request->boolean('share');
        $skillStatuses = $this->reportSkillStatuses($data['skill_statuses'] ?? null);

        $report = SessionReport::query()->create([
            'coach_id' => $coach->id,
            'athlete_id' => $profile['athlete_id'] ?? null,
            'athlete_name' => $profile['name'] ?? null,
            'keywords' => $data['keywords'] ?? null,
            'skill_statuses' => $skillStatuses ?: null,
            'coach_notes_wins' => $data['coach_notes_wins'] ?? null,
            'coach_notes_work_ons' => $data['coach_notes_work_ons'] ?? null,
            'focus' => $data['focus'],
            'went_well' => $data['went_well'],
            'needs_work' => $data['needs_work'],
            'home_plan' => $data['home_plan'],
            'summary' => $data['summary'] ?? null,
            'recommended_videos' => $videos ?: null,
            'shared_with_player' => $share,
            'shared_at' => $share ? now() : null,
            'ai_source' => $data['ai_source'] ?? null,
        ]);

        $status = $share
            ? 'Report saved and shared with '.$profile['name'].'.'
            : 'Report saved for '.$profile['name'].'.';

        return redirect()
            ->route('coach.players.show', ['player' => $profile['slug'], 'tab' => 'goals'])
            ->with('status', $status)
            ->with('open_goals_tab', true);
    }

    /** Reopen a saved report so the coach can fix the feedback or fill in missed ratings. */
    public function editReport(SessionReport $report): View
    {
        $coach = $this->currentCoach();
        abort_unless((int) $report->coach_id === (int) $coach->id, 404);

        $profile = $this->profileForRecord($coach, $report->athlete_id, $report->athlete_name);

        return view('coach.add-report', [
            'player' => $profile ?: [
                'slug' => $report->athlete_id ? (string) $report->athlete_id : Str::slug((string) $report->athlete_name),
                'name' => $report->athlete_name ?: 'Player',
                'age' => '—',
                'sport' => '—',
            ],
            'roster' => [],
            'ollamaReady' => app(OllamaReportService::class)->isReady(),
            'generateUrl' => route('coach.add-report.generate'),
            'storeUrl' => route('coach.reports.update', $report),
            'report' => $report,
            'backUrl' => $profile ? route('coach.players.show', ['player' => $profile['slug'], 'tab' => 'goals']) : route('coach.player-overview'),
        ]);
    }

    public function updateReport(Request $request, SessionReport $report): RedirectResponse
    {
        $coach = $this->currentCoach();
        abort_unless((int) $report->coach_id === (int) $coach->id, 404);

        $data = $request->validate([
            'keywords' => ['nullable', 'string', 'max:255'],
            'skill_statuses' => ['nullable', 'string', 'max:2000'],
            'coach_notes_wins' => ['nullable', 'string', 'max:2000'],
            'coach_notes_work_ons' => ['nullable', 'string', 'max:2000'],
            'focus' => ['required', 'string', 'max:5000'],
            'went_well' => ['required', 'string', 'max:5000'],
            'needs_work' => ['required', 'string', 'max:5000'],
            'home_plan' => ['required', 'string', 'max:5000'],
            'summary' => ['nullable', 'string', 'max:1000'],
            'recommended_videos' => ['nullable', 'string', 'max:4000'],
            'ai_source' => ['nullable', 'string', 'max:40'],
            'share' => ['nullable', 'boolean'],
        ]);

        // A report the player can already see stays shared; the player just sees the update.
        $wasShared = (bool) $report->shared_with_player;
        $share = $wasShared || $request->boolean('share');

        $report->update([
            'keywords' => $data['keywords'] ?? null,
            'skill_statuses' => $this->reportSkillStatuses($data['skill_statuses'] ?? null) ?: null,
            'coach_notes_wins' => $data['coach_notes_wins'] ?? null,
            'coach_notes_work_ons' => $data['coach_notes_work_ons'] ?? null,
            'focus' => $data['focus'],
            'went_well' => $data['went_well'],
            'needs_work' => $data['needs_work'],
            'home_plan' => $data['home_plan'],
            'summary' => $data['summary'] ?? null,
            'recommended_videos' => $this->reportVideos($data['recommended_videos'] ?? null) ?: null,
            'ai_source' => $data['ai_source'] ?? $report->ai_source,
            'shared_with_player' => $share,
            'shared_at' => $report->shared_at ?? ($share ? now() : null),
        ]);

        $name = $report->athlete_name ?: 'the player';
        $status = match (true) {
            $wasShared => 'Report updated. '.$name.' will see the changes.',
            $share => 'Report updated and shared with '.$name.'.',
            default => 'Report updated.',
        };

        $profile = $this->profileForRecord($coach, $report->athlete_id, $report->athlete_name);
        if (! $profile) {
            return redirect()->route('coach.player-overview')->with('status', $status);
        }

        return redirect()
            ->route('coach.players.show', ['player' => $profile['slug'], 'tab' => 'goals'])
            ->with('status', $status)
            ->with('open_goals_tab', true);
    }

    public function storeNote(Request $request, string $player): RedirectResponse
    {
        $coach = $this->currentCoach();
        $profile = $this->resolvePlayerProfile($coach, $player);
        abort_unless($profile, 404);

        $validator = $this->noteValidator($request);
        if ($validator->fails()) {
            return $this->backToNotes($profile)->withErrors($validator, 'note')->withInput();
        }

        CoachPlayerNote::query()->create([
            'coach_id' => $coach->id,
            'athlete_id' => $profile['athlete_id'] ?? null,
            'athlete_name' => $profile['name'] ?? null,
            'body' => trim((string) $validator->validated()['body']),
        ]);

        return $this->backToNotes($profile)->with('status', 'Note saved. Only you can see it.');
    }

    public function updateNote(Request $request, string $player, CoachPlayerNote $note): RedirectResponse
    {
        $coach = $this->currentCoach();
        $profile = $this->ownedNoteProfile($coach, $player, $note);

        $validator = $this->noteValidator($request);
        if ($validator->fails()) {
            return $this->backToNotes($profile)->withErrors($validator, 'note')->withInput();
        }

        $note->update(['body' => trim((string) $validator->validated()['body'])]);

        return $this->backToNotes($profile)->with('status', 'Note updated.');
    }

    public function destroyNote(string $player, CoachPlayerNote $note): RedirectResponse
    {
        $coach = $this->currentCoach();
        $profile = $this->ownedNoteProfile($coach, $player, $note);
        $note->delete();

        return $this->backToNotes($profile)->with('status', 'Note removed.');
    }

    public function profile(): View
    {
        $coach = $this->currentCoach()->load(['location', 'towns']);

        return view('coach.profile', [
            'coach' => $coach,
            'towns' => Town::query()->ordered()->get(['id', 'name']),
            'experienceOptions' => Coach::EXPERIENCE_OPTIONS,
            'ageOptions' => Coach::AGE_OPTIONS,
            'missingFields' => $coach->missingProfileFields(),
            'isComplete' => $coach->isProfileComplete(),
        ]);
    }

    public function status(): JsonResponse
    {
        $coach = $this->currentCoach()->fresh();
        $hidden = $coach->status === 'active' && ! $coach->isListed();

        return response()->json([
            'coach_id' => $coach->id,
            'status' => $coach->status,
            'label' => ucfirst((string) $coach->status),
            'title' => $hidden ? 'Your profile is hidden from families' : match ($coach->status) {
                'active' => 'You’re live on Find a Coach',
                'paused' => 'Your listing was paused',
                'pending' => Coach::approvalRequired() ? 'Your listing is pending review' : 'Finish your profile to go live',
                default => 'Listing status updated',
            },
            'message' => $hidden ? 'Choose a plan on your dashboard to show your profile on Find a Coach.' : match ($coach->status) {
                'active' => 'Your profile is live. Athletes can now discover and book you.',
                'paused' => 'An admin paused your profile. You’re hidden from Find a Coach until reactivated.',
                'pending' => Coach::approvalRequired()
                    ? 'Complete your profile, then wait for admin approval to go live.'
                    : 'Complete your profile and you’ll go live on Find a Coach as soon as you save.',
                default => 'Your CoachNear listing status is now '.$coach->status.'.',
            },
            'profile_url' => route('coach.profile'),
            'is_complete' => $coach->isReadyForListing(),
        ]);
    }

    public function updateProfile(Request $request): RedirectResponse
    {
        $coach = $this->currentCoach();

        $data = $request->validate([
            'display_name' => ['required', 'string', 'max:120'],
            'phone' => ['required', 'string', 'max:40', new PhoneNumber,
                function (string $attribute, mixed $value, \Closure $fail) use ($request) {
                    if (config('coachnow.sms.coaches') && $request->boolean('sms_opt_in') && User::textableNumber((string) $value) === null) {
                        $fail('Texts can only go to US or Canadian mobile numbers.');
                    }
                },
            ],
            'sms_opt_in' => ['nullable', 'boolean'],
            'sports' => ['required', 'array', 'min:1'],
            'sports.*' => ['string', Rule::in(User::SPORTS)],
            'specialties' => ['required', 'array', 'min:1'],
            'specialties.*' => ['string', Rule::in(Coach::SPECIALTIES)],
            'experience' => ['required', 'string', Rule::in(Coach::EXPERIENCE_OPTIONS)],
            'ages' => ['required', 'string', 'max:80'],
            'towns' => ['required', 'array', 'min:1'],
            'towns.*' => ['integer', 'exists:towns,id'],
            'rate' => ['required', 'numeric', 'min:0', 'max:9999'],
            'group_rate' => ['nullable', 'numeric', 'min:0', 'max:9999'],
            'max_group_size' => ['nullable', 'integer', 'min:2', 'max:30'],
            'buffer_minutes' => ['nullable', 'integer', Rule::in([0, 5, 10, 15, 20, 30])],
            'custom_services' => ['nullable', 'string', 'max:300'],
            'payment_instructions' => ['nullable', 'string', 'max:500'],
            'bio' => ['nullable', 'string', 'max:2000'],
            'languages_spoken' => ['nullable', 'string', 'max:255'],
            'coaching_philosophy' => ['nullable', 'string', 'max:5000'],
            'cred_cpr' => ['nullable', 'boolean'],
            'cred_license' => ['nullable', 'string', 'max:160'],
            'cred_insurance' => ['nullable', 'boolean'],
            'cred_other' => ['nullable', 'string', 'max:255'],
            'photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
            'remove_photo' => ['nullable', 'boolean'],
            'photo_zoom' => ['nullable', 'numeric', 'min:'.Coach::PHOTO_ZOOM_MIN, 'max:'.Coach::PHOTO_ZOOM_MAX],
            'photo_focus_x' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'photo_focus_y' => ['nullable', 'numeric', 'min:0', 'max:100'],
        ]);
        foreach (['photo_zoom', 'photo_focus_x', 'photo_focus_y'] as $field) {
            if (array_key_exists($field, $data) && $data[$field] === null) {
                unset($data[$field]);
            }
        }

        $data['max_group_size'] = (int) ($data['max_group_size'] ?? 6);
        // "Goalkeeper Training, Strength & Conditioning" → up to 6 extra bookable services.
        $data['custom_services'] = collect(explode(',', (string) ($data['custom_services'] ?? '')))
            ->map(fn ($s) => Str::limit(trim($s), 40, ''))
            ->filter()
            ->unique()
            ->take(6)
            ->values()
            ->all() ?: null;
        $data['buffer_minutes'] = (int) ($data['buffer_minutes'] ?? 0);

        $sports = array_values(array_unique($data['sports']));
        $specialties = array_values(array_unique($data['specialties']));
        $townIds = array_values(array_unique(array_map('intval', $data['towns'])));
        unset($data['sports'], $data['specialties'], $data['towns']);

        if ($request->boolean('remove_photo') && ! $request->hasFile('photo')) {
            $coach->deleteStoredPhoto();
            $data['photo_path'] = null;
            $data['photo_zoom'] = $data['photo_focus_x'] = $data['photo_focus_y'] = null;
            $data['photo_width'] = $data['photo_height'] = null;
        }

        if ($request->hasFile('photo')) {
            $coach->deleteStoredPhoto();
            $data['photo_path'] = $request->file('photo')->store('coach-photos', 'public');
            // Measured from the saved file below, never taken from the browser.
            $data['photo_width'] = $data['photo_height'] = null;
        }

        $credentials = [];
        if ($request->boolean('cred_cpr')) {
            $credentials[] = ['type' => 'cpr', 'label' => 'CPR Certified'];
        }
        if (filled($data['cred_license'] ?? null)) {
            $credentials[] = ['type' => 'license', 'label' => trim((string) $data['cred_license'])];
        }
        if ($request->boolean('cred_insurance')) {
            $credentials[] = ['type' => 'insurance', 'label' => 'Insured'];
        }
        if (filled($data['cred_other'] ?? null)) {
            $credentials[] = ['type' => 'other', 'label' => trim((string) $data['cred_other'])];
        }
        $data['credentials'] = $credentials;

        unset(
            $data['photo'],
            $data['remove_photo'],
            $data['cred_cpr'],
            $data['cred_license'],
            $data['cred_insurance'],
            $data['cred_other']
        );

        $data['last_active_at'] = now();

        $coach->update($data);
        if ($request->hasFile('photo')) {
            $coach->rememberPhotoSize();
        }
        $coach->towns()->sync($townIds);
        $coach->syncSportsAndSpecialties($sports, $specialties);
        $coach->user?->update(['sport' => $sports[0] ?? $coach->sport, 'phone' => trim($data['phone'])]);
        $this->saveTextAlerts($request, $coach);
        $coach->refresh();

        if ($coach->shouldFlagForApprovalReview()) {
            $coach->forceFill(['approval_status' => 'flagged'])->save();
        }

        $wentLive = $coach->publishIfReady();
        if ($wentLive) {
            app(AppMailer::class)->notifyCoachWentLive($coach);
        }

        $message = match (true) {
            $coach->status === 'active' && ! $coach->isListed() => 'Profile saved. It’s hidden from families until you choose a plan on your dashboard.',
            $wentLive => 'Profile saved. You’re now live on Find a Coach, so families can find and book you.',
            $coach->status === 'active' => 'Profile updated. Your Find a Coach card is live.',
            $coach->status === 'paused' => 'Profile saved. Your listing is paused, so you stay hidden from Find a Coach until an admin turns it back on.',
            ! $coach->isReadyForListing() => Coach::approvalRequired()
                ? 'Profile saved. Finish the remaining fields so an admin can approve you.'
                : 'Profile saved. Add the remaining fields to go live on Find a Coach: '.implode(', ', $coach->missingListingFields()).'.',
            default => 'Profile saved. An admin will review and approve your listing.',
        };

        return redirect()
            ->route('coach.profile')
            ->with('success', $message);
    }

    private function currentCoach(): Coach
    {
        $coach = auth()->user()?->coach;

        if (! $coach) {
            abort(403, 'Coach profile required.');
        }

        return $coach;
    }

    private function resolveWeekStart(?string $week): Carbon
    {
        if ($week) {
            try {
                return Carbon::parse($week)->startOfWeek(Carbon::MONDAY);
            } catch (\Throwable) {
                // fall through
            }
        }

        return Carbon::today()->startOfWeek(Carbon::MONDAY);
    }

    private function resolveFocusDate(?string $value): Carbon
    {
        if ($value) {
            try {
                return Carbon::parse($value)->startOfDay();
            } catch (\Throwable) {
                // fall through
            }
        }

        return Carbon::today()->startOfDay();
    }

    private function calendarDays(Carbon $start, int $count = 7): array
    {
        $today = Carbon::today()->toDateString();
        $base = $start->copy()->startOfDay();

        return collect(range(0, max(1, $count) - 1))->map(function (int $offset) use ($base, $today) {
            $day = $base->copy()->addDays($offset);

            return [
                'name' => strtoupper($day->format('D')),
                'num' => $day->format('j'),
                'iso' => $day->toDateString(),
                'dow' => (int) $day->dayOfWeek,
                'today' => $day->toDateString() === $today,
            ];
        })->all();
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     */
    private function mapBookingsToCalendar(Collection $bookings, Carbon $weekStart): array
    {
        $seenGroups = [];
        $events = [];

        foreach ($bookings as $booking) {
            if ($booking->group_session_id) {
                if (isset($seenGroups[$booking->group_session_id])) {
                    continue;
                }
                $seenGroups[$booking->group_session_id] = true;
            }

            $sessionDay = $booking->session_date?->copy()->startOfDay();
            $weekDay = $weekStart->copy()->startOfDay();
            $dayIndex = $sessionDay
                ? (int) $weekDay->diffInDays($sessionDay, false)
                : 0;
            $dayIndex = max(0, min(31, $dayIndex));
            $time = $booking->session_time
                ? Carbon::parse($booking->session_time)->format('G:i')
                : '9:00';
            $duration = (int) ($booking->duration_minutes ?? 60);

            [$hours, $minutes] = array_map('intval', explode(':', $time));
            [$gridStart, $gridEnd] = $this->calendarRows($hours, $minutes, $duration);

            $timeLabel = $booking->session_time
                ? Carbon::parse($booking->session_time)->format('g:i A')
                : '';

            $group = $booking->groupSession;
            $playerCount = $group ? $group->bookedCount() : 1;
            $title = $group
                ? ($group->session_type.' · '.$group->capacityLabel())
                : $booking->displayName();

            $events[] = [
                'kind' => 'booking',
                'id' => $booking->id,
                'group_session_id' => $booking->group_session_id,
                'day' => $dayIndex,
                'date' => $booking->session_date?->toDateString(),
                'start' => $time,
                'start_hi' => sprintf('%02d:%02d', $hours, $minutes),
                'time_label' => $timeLabel,
                'duration' => $duration,
                'title' => $title,
                'type' => $booking->session_type ?? 'Session',
                'players' => $playerCount,
                'max_players' => $group?->max_players,
                'is_public' => (bool) ($group?->is_public ?? false),
                'age_range' => $group?->age_range,
                'notes' => $booking->notes,
                'tone' => $booking->tone(),
                'location' => $booking->location?->name,
                'location_id' => $booking->location_id,
                'date_label' => $booking->session_date?->format('D, M j') ?? '',
                'gridStart' => $gridStart,
                'gridEnd' => $gridEnd,
                'draggable' => true,
            ];
        }

        return $events;
    }

    /**
     * @param  Collection<int, CoachTimeBlock>  $blocks
     */
    private function mapTimeBlocksToCalendar(Collection $blocks, Carbon $weekStart): array
    {
        return $blocks->map(function (CoachTimeBlock $block) use ($weekStart) {
            $sessionDay = $block->block_date?->copy()->startOfDay();
            $weekDay = $weekStart->copy()->startOfDay();
            $dayIndex = $sessionDay
                ? (int) $weekDay->diffInDays($sessionDay, false)
                : 0;
            $dayIndex = max(0, min(31, $dayIndex));
            $time = Carbon::parse($block->start_time)->format('G:i');
            $duration = $block->durationMinutes();

            [$hours, $minutes] = array_map('intval', explode(':', $time));
            [$gridStart, $gridEnd] = $this->calendarRows($hours, $minutes, $duration);

            return [
                'kind' => 'personal',
                'id' => $block->id,
                'day' => $dayIndex,
                'date' => $block->block_date?->toDateString(),
                'start' => $time,
                'time_label' => $block->startTimeLabel().' – '.$block->endTimeLabel(),
                'duration' => $duration,
                'title' => $block->title ?: 'Personal time',
                'type' => 'Personal',
                'players' => 0,
                'tone' => 'personal',
                'location' => null,
                'date_label' => $block->block_date?->format('D, M j') ?? '',
                'gridStart' => $gridStart,
                'gridEnd' => $gridEnd,
            ];
        })->values()->all();
    }

    /**
     * @param  Collection<int, Booking>  $bookings
     * @param  Collection<int, CoachTimeBlock>  $blocks
     * @return list<array<string, mixed>>
     */
    private function monthCells(Carbon $monthStart, Collection $bookings, Collection $blocks): array
    {
        $gridStart = $monthStart->copy()->startOfWeek(Carbon::MONDAY);
        $gridEnd = $monthStart->copy()->endOfMonth()->endOfWeek(Carbon::SUNDAY);
        $today = Carbon::today()->toDateString();
        $cells = [];

        $cursor = $gridStart->copy();
        while ($cursor->lte($gridEnd)) {
            $iso = $cursor->toDateString();
            $dayBookings = $bookings->filter(fn (Booking $b) => $b->session_date?->toDateString() === $iso);
            $dayBlocks = $blocks->filter(fn (CoachTimeBlock $b) => $b->block_date?->toDateString() === $iso);

            $cells[] = [
                'iso' => $iso,
                'num' => $cursor->format('j'),
                'in_month' => $cursor->month === $monthStart->month,
                'today' => $iso === $today,
                'booking_count' => $dayBookings->count(),
                'personal_count' => $dayBlocks->count(),
                'labels' => $dayBookings->take(3)->map(fn (Booking $b) => $b->displayName())->values()->all(),
            ];
            $cursor->addDay();
        }

        return $cells;
    }

    private function preferWeekWithSessions(Coach $coach, Carbon $weekStart): Carbon
    {
        $thisWeekCount = Booking::query()
            ->forCoach($coach->id)
            ->confirmed()
            ->inWeek($weekStart)
            ->count();

        if ($thisWeekCount > 0) {
            return $weekStart;
        }

        $nearest = Booking::query()
            ->forCoach($coach->id)
            ->confirmed()
            ->upcoming()
            ->first();

        if (! $nearest) {
            $nearest = Booking::query()
                ->forCoach($coach->id)
                ->confirmed()
                ->orderByDesc('session_date')
                ->orderByDesc('session_time')
                ->first();
        }

        if (! $nearest?->session_date) {
            return $weekStart;
        }

        return $nearest->session_date->copy()->startOfWeek(Carbon::MONDAY);
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function rosterFromBookings(Coach $coach): Collection
    {
        $bookings = Booking::query()
            ->forCoach($coach->id)
            ->where('status', '!=', 'cancelled')
            ->whereDate('session_date', '>=', now()->subYear()->toDateString())
            ->with(['athlete:id,name,sport', 'location:id,name'])
            ->orderByDesc('session_date')
            ->orderByDesc('session_time')
            ->limit(250)
            ->get();

        return $bookings
            ->groupBy(fn (Booking $b) => $b->athlete_id ? 'u:'.$b->athlete_id : 'n:'.Str::lower($b->displayName()))
            ->map(function (Collection $group) use ($coach) {
                /** @var Booking $first */
                $first = $group->sortByDesc(fn (Booking $b) => $b->session_date?->timestamp ?? 0)->first();
                $name = $first->displayName();
                $slug = $first->athleteSlug();
                $upcoming = $group
                    ->filter(fn (Booking $b) => $b->isUpcoming())
                    ->sortBy(fn (Booking $b) => ($b->session_date?->timestamp ?? 0).' '.($b->session_time ?? ''))
                    ->first();
                $latestType = $first->session_type ?? 'General';

                $parts = preg_split('/\s+/', trim($name)) ?: [];
                $initials = collect($parts)->map(fn ($p) => strtoupper(substr($p, 0, 1)))->take(2)->implode('');

                // The family's own CoachNear membership (not the coach's plan).
                $family = $first->athlete;
                $membership = match (true) {
                    ! $family => 'Not a member',
                    $family->isComplimentaryMember() => 'Complimentary member',
                    $family->hasPaidMembership() => 'Family member',
                    $family->isOnFreeTrial() => 'Free trial until '.$family->trial_ends_at->format('M j, Y'),
                    default => 'Not a member',
                };

                return [
                    'slug' => $slug,
                    'athlete_id' => $first->athlete_id,
                    'name' => $name,
                    'initials' => $initials ?: 'PL',
                    'age' => '—',
                    'sport' => $first->athlete?->sport ?: '—',
                    'sessions' => $group->count(),
                    'focus' => $latestType,
                    'next' => $upcoming?->whenLabel() ?? 'No upcoming',
                    'reportDue' => false,
                    'member_since' => $group->min('created_at')?->format('M Y') ?? '',
                    'plan' => $membership,
                    'plan_status' => $membership,
                    'plan_renews' => '',
                    'total_sessions' => $group->count(),
                    'streak' => '—',
                    'progress' => 'Active',
                    'last_session' => $group->sortByDesc(fn (Booking $b) => $b->session_date?->timestamp ?? 0)->first()?->session_date?->format('M j, Y') ?? '',
                    'current_focus' => 'Continue working on '.strtolower($latestType).'.',
                    'next_session' => $upcoming
                        ? $upcoming->whenLabel().($upcoming->location?->name ? ' · '.$upcoming->location->name : '')
                        : 'No upcoming session',
                ];
            })
            ->sortBy('name', SORT_NATURAL | SORT_FLAG_CASE)
            ->values();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function resolvePlayerProfile(Coach $coach, string $slug): ?array
    {
        if ($slug === '') {
            return null;
        }

        return $this->rosterFromBookings($coach)->first(function (array $player) use ($slug) {
            return $player['slug'] === $slug
                || (string) ($player['athlete_id'] ?? '') === $slug
                || Str::slug($player['name']) === $slug;
        });
    }

    /**
     * The roster entry for a saved report or note: same account, or same name for guest players.
     *
     * @return array<string, mixed>|null
     */
    private function profileForRecord(Coach $coach, ?int $athleteId, ?string $name): ?array
    {
        return $this->rosterFromBookings($coach)->first(function (array $player) use ($athleteId, $name) {
            if ($athleteId) {
                return (int) ($player['athlete_id'] ?? 0) === $athleteId;
            }

            return empty($player['athlete_id']) && Str::lower((string) $player['name']) === Str::lower(trim((string) $name));
        });
    }

    /**
     * Limit a query on records with athlete_id / athlete_name to one roster player.
     *
     * @param  array<string, mixed>  $profile
     */
    private function whereSamePlayer($query, array $profile): void
    {
        if (! empty($profile['athlete_id'])) {
            $query->where('athlete_id', $profile['athlete_id']);
        } else {
            $query->whereNull('athlete_id')->where('athlete_name', $profile['name'] ?? '');
        }
    }

    /**
     * The player a note belongs to, or 404 when it isn't this coach's note for this player.
     *
     * @return array<string, mixed>
     */
    private function ownedNoteProfile(Coach $coach, string $player, CoachPlayerNote $note): array
    {
        $profile = $this->resolvePlayerProfile($coach, $player);
        $samePlayer = $profile && (! empty($profile['athlete_id'])
            ? (int) $note->athlete_id === (int) $profile['athlete_id']
            : empty($note->athlete_id) && Str::lower((string) $note->athlete_name) === Str::lower((string) $profile['name']));

        abort_unless((int) $note->coach_id === (int) $coach->id && $samePlayer, 404);

        return $profile;
    }

    private function noteValidator(Request $request): \Illuminate\Validation\Validator
    {
        return Validator::make($request->all(), [
            'body' => ['required', 'string', 'max:2000'],
        ], [
            'body.required' => 'Write something before saving the note.',
            'body.max' => 'Keep notes under 2,000 characters.',
        ]);
    }

    /** @param  array<string, mixed>  $profile */
    private function backToNotes(array $profile): RedirectResponse
    {
        return redirect()->route('coach.players.show', ['player' => $profile['slug'], 'tab' => 'notes']);
    }

    /** @return list<array{title: string, meta: string}> */
    private function reportVideos(?string $json): array
    {
        $decoded = json_decode((string) $json, true);
        if (! is_array($decoded)) {
            return [];
        }

        return collect($decoded)
            ->filter(fn ($row) => is_array($row) && filled($row['title'] ?? null))
            ->map(fn ($row) => [
                'title' => Str::limit((string) $row['title'], 80),
                'meta' => Str::limit((string) ($row['meta'] ?? 'Technique guide'), 40),
            ])
            ->take(3)
            ->values()
            ->all();
    }

    /**
     * Coach-picked status per skill (shown on the player's Skill progress).
     *
     * @return list<array{skill: string, status: string}>
     */
    private function reportSkillStatuses(?string $json): array
    {
        return collect(json_decode((string) ($json ?: '[]'), true) ?: [])
            ->filter(fn ($row) => is_array($row) && filled($row['skill'] ?? null)
                && in_array($row['status'] ?? null, ['strong', 'developing', 'needs_work'], true))
            ->map(fn ($row) => ['skill' => Str::limit(trim((string) $row['skill']), 60, ''), 'status' => $row['status']])
            ->take(5)
            ->values()
            ->all();
    }

    /**
     * @param  array<string, mixed>  $profile
     * @return Collection<int, Booking>
     */
    private function playerBookings(Coach $coach, array $profile): Collection
    {
        $query = Booking::query()
            ->forCoach($coach->id)
            ->where('status', '!=', 'cancelled')
            ->with('location')
            ->orderByDesc('session_date')
            ->orderByDesc('session_time');

        if (! empty($profile['athlete_id'])) {
            $query->where('athlete_id', $profile['athlete_id']);
        } else {
            $query->whereNull('athlete_id')->where('athlete_name', $profile['name']);
        }

        return $query->limit(20)->get();
    }

    /** Coach booking texts, when they're switched on for coaches (COACHNOW_SMS_COACHES). */
    private function saveTextAlerts(Request $request, Coach $coach): void
    {
        $user = $coach->user;
        if (! $user || ! config('coachnow.sms.coaches') || ! $request->has('sms_opt_in')) {
            return;
        }

        $optIn = $request->boolean('sms_opt_in');
        $turningOn = $optIn && ! $user->sms_opt_in;
        $user->forceFill([
            'sms_opt_in' => $optIn,
            'sms_opt_in_at' => $turningOn ? now() : $user->sms_opt_in_at,
        ])->save();

        if ($turningOn) {
            app(\App\Services\TextAlerts::class)->welcome($user);
        }
    }
}
