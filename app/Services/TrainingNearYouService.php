<?php

namespace App\Services;

use App\Models\Coach;
use App\Models\CoachGroupSession;
use App\Models\SessionRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class TrainingNearYouService
{
    /** How far ahead Open Group Sessions and session requests are listed: 8 weeks. */
    public const WINDOW_DAYS = 56;

    /**
     * @param  array{lat:float,lng:float}|null  $origin
     * @return list<array<string, mixed>>
     */
    public function openGroupSessions(
        ?array $origin,
        ?int $radiusMiles = null,
        ?string $sport = null,
        ?string $age = null,
        int $days = self::WINDOW_DAYS,
        int $limit = 40,
    ): array {
        $from = now()->startOfDay();
        $to = now()->addDays(max(1, $days))->endOfDay();

        $groups = CoachGroupSession::query()
            ->with(['coach.user', 'location'])
            ->where('is_public', true)
            ->whereIn('status', ['open', 'full'])
            ->whereDate('session_date', '>=', $from->toDateString())
            ->whereDate('session_date', '<=', $to->toDateString())
            ->whereHas('coach', fn ($q) => $q->listed())
            // A group made from a family's request is listed as that request, never twice.
            ->whereDoesntHave('bookings', fn ($q) => $q->whereNotNull('session_request_id'))
            ->orderBy('session_date')
            ->orderBy('session_time')
            ->get();

        return $this->mapAndFilterGroups($groups, $origin, $radiusMiles, $sport, $age, $limit);
    }

    /**
     * Everything families can join, for the Open Group Sessions list: coaches' open groups and
     * camps and families' requested group sessions together, nearest (or soonest) first. A null
     * radius lists every distance.
     *
     * @param  array{lat:float,lng:float}|null  $origin
     * @return list<array<string, mixed>>
     */
    public function openSessions(
        ?array $origin,
        ?int $radiusMiles = null,
        ?string $sport = null,
        ?string $age = null,
        int $limit = 120,
    ): array {
        $rows = collect($this->openGroupSessions($origin, $radiusMiles, $sport, $age, self::WINDOW_DAYS, $limit))
            ->concat($this->openSessionRequests($origin, $radiusMiles, $sport, $age, self::WINDOW_DAYS, $limit));

        if ($origin) {
            $near = $rows->filter(fn (array $row) => $row['distance_miles'] !== null)
                ->sortBy([['distance_miles', 'asc'], ['sort_key', 'asc']]);
            $rows = $near->concat($rows->filter(fn (array $row) => $row['distance_miles'] === null)->sortBy('sort_key'));
        } else {
            $rows = $rows->sortBy('sort_key');
        }

        return $rows->take($limit)->values()->all();
    }

    /**
     * Requested group sessions families can see and join: before a coach accepts, and after
     * while the coach keeps it open. Group requests show even when sent to chosen coaches;
     * a 1-on-1 request is never listed.
     *
     * @param  array{lat:float,lng:float}|null  $origin
     * @return list<array<string, mixed>>
     */
    public function openSessionRequests(
        ?array $origin,
        ?int $radiusMiles = null,
        ?string $sport = null,
        ?string $age = null,
        int $days = self::WINDOW_DAYS,
        int $limit = 40,
    ): array {
        $from = now()->startOfDay();
        $to = now()->addDays(max(1, $days))->endOfDay();

        $requests = SessionRequest::query()
            ->with(['location', 'town', 'requester', 'players', 'hostCoach', 'invitedCoaches'])
            ->whereIn('status', ['open', 'hosted', 'awaiting_deposit', 'confirmed'])
            ->where(function ($q) use ($from, $to) {
                $q->whereNull('session_date')
                    ->orWhere(function ($dated) use ($from, $to) {
                        $dated->whereDate('session_date', '>=', $from->toDateString())
                            ->whereDate('session_date', '<=', $to->toDateString());
                    });
            })
            ->orderBy('session_date')
            ->orderBy('session_time')
            ->limit(80)
            ->get();

        // Hide 1-on-1s, and sessions that are full, closed by the coach, past the 1-hour join
        // cutoff, or whose "accept by" deadline passed without a coach.
        $requests = $requests->reject(fn (SessionRequest $r) => ! $r->isGroupRequest()
            || $r->isClosedToJoins()
            || $r->isJoinClosed()
            || $r->isUnhostedAndExpired()
            || $r->isFull());

        return $this->mapAndFilterRequests($requests, $origin, $radiusMiles, $sport, $age, $limit);
    }

    /**
     * Featured cards for homepage (nearest / soonest public opportunities).
     *
     * @param  array{lat:float,lng:float}|null  $origin
     * @return list<array<string, mixed>>
     */
    public function featured(?array $origin = null, int $limit = 4): array
    {
        $merge = function (?array $originPoint, int $radius) use ($limit): array {
            $groups = $this->openGroupSessions($originPoint, $radius, null, null, self::WINDOW_DAYS, $limit);
            $requests = $this->openSessionRequests($originPoint, $radius, null, null, self::WINDOW_DAYS, $limit);

            return collect($groups)
                ->map(fn (array $row) => array_merge($row, ['kind' => 'group']))
                ->concat(collect($requests)->map(fn (array $row) => array_merge($row, ['kind' => 'request'])))
                ->sortBy(fn (array $row) => ($row['distance_miles'] ?? 9999).'|'.($row['sort_key'] ?? ''))
                ->take($limit)
                ->values()
                ->all();
        };

        $rows = $merge($origin, $origin ? 20 : 999);

        // Keep the homepage useful when geo returns nothing in-radius.
        if ($origin && $rows === []) {
            $rows = $merge(null, 999);
        }

        return $rows;
    }

    /**
     * Open marketplace session requests a coach can accept near their primary park or town.
     *
     * @return list<array<string, mixed>>
     */
    public function coachOpportunities(Coach $coach, int $radiusMiles = 20, int $limit = 5): array
    {
        if (! $coach->hasFullAccess()) {
            return [];
        }

        $coach->loadMissing(['location', 'towns']);
        // Primary park, else the coach's first town.
        $origin = $coach->originPoint();

        $from = now()->startOfDay();
        $to = now()->addDays(14)->endOfDay();

        $requests = SessionRequest::query()
            ->with(['location', 'requester', 'players'])
            ->where('status', 'open')
            ->whereNull('requested_coach_id')
            ->whereDoesntHave('invitedCoaches')
            ->where(function ($q) use ($from, $to) {
                $q->whereNull('session_date')
                    ->orWhere(function ($dated) use ($from, $to) {
                        $dated->whereDate('session_date', '>=', $from->toDateString())
                            ->whereDate('session_date', '<=', $to->toDateString());
                    });
            })
            ->orderBy('session_date')
            ->orderBy('session_time')
            ->limit(80)
            ->get();

        $rows = $this->mapAndFilterRequests(
            $requests,
            $origin,
            $origin ? $radiusMiles : 999,
            null,
            null,
            $limit
        );

        // If nothing is within radius, still surface soonest open marketplace requests.
        if ($origin && $rows === []) {
            $rows = $this->mapAndFilterRequests($requests, null, 999, null, null, $limit);
        }

        return collect($rows)
            ->map(fn (array $row) => array_merge($row, [
                'kind' => 'request',
                'view_url' => route('coach.dashboard', ['requests' => 'open']),
                'view_label' => 'Review & accept',
            ]))
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, CoachGroupSession>  $groups
     * @param  array{lat:float,lng:float}|null  $origin
     * @return list<array<string, mixed>>
     */
    private function mapAndFilterGroups(
        Collection $groups,
        ?array $origin,
        ?int $radiusMiles,
        ?string $sport,
        ?string $age,
        int $limit,
    ): array {
        $sport = $sport !== null && $sport !== '' ? strtolower($sport) : null;
        $age = $age !== null && $age !== '' ? $age : null;

        $rows = $groups->map(function (CoachGroupSession $group) use ($origin) {
            $coach = $group->coach;
            $location = $group->location;
            $distance = ($origin && $location)
                ? $location->distanceMilesFrom($origin['lat'], $origin['lng'])
                : null;
            $meta = $group->toParentSlotArray();
            $sports = $coach?->sportsList() ?? [];
            $price = $group->price_per_player !== null
                ? (float) $group->price_per_player
                : (float) ($coach?->rate ?? 0);

            if ($group->is_public) {
                $group->ensureShareToken();
            }

            return [
                'id' => $group->id,
                'kind' => 'group',
                // Open group (yellow) or camp/clinic (purple); requests are 'request' (red).
                'category' => CoachGroupSession::isCampType($group->session_type) ? 'camp' : 'group',
                'title' => $group->session_type ?: 'Group training',
                'coach_name' => $coach?->display_name ?? 'Coach',
                'coach_token' => $coach?->publicToken(),
                // The group's own sport; older groups without one fall back to the coach's sports.
                'sport' => $group->sportLabel(),
                'sports' => $group->sport ? [$group->sport] : $sports,
                'age_range' => $group->age_range,
                'location_name' => $location?->name ?? 'Field TBD',
                'location_area' => $location?->area,
                'date' => $group->session_date?->toDateString(),
                'date_label' => $group->session_date?->format('D, M j'),
                'time_label' => $group->timeLabel(),
                'price' => $price,
                'price_label' => '$'.number_format($price, 0).' / player',
                'booked_count' => $meta['booked_count'],
                'max_players' => $meta['max_players'],
                'spots_remaining' => $meta['spots_remaining'],
                'full' => $meta['full'],
                'joinable' => $meta['joinable'],
                'capacity_label' => $meta['capacity_label'],
                'distance_miles' => $distance,
                'share_url' => $group->is_public ? $group->shareUrl() : null,
                'book_url' => $coach
                    ? route('book-coach', ['coach' => $coach->publicToken(), 'group' => $group->id])
                    : null,
                'sort_key' => ($group->session_date?->toDateString() ?? '9999').'|'.substr((string) $group->session_time, 0, 5),
            ];
        });

        return $this->applyCommonFilters($rows, $origin, $radiusMiles, $sport, $age, $limit);
    }

    /**
     * @param  Collection<int, SessionRequest>  $requests
     * @param  array{lat:float,lng:float}|null  $origin
     * @return list<array<string, mixed>>
     */
    private function mapAndFilterRequests(
        Collection $requests,
        ?array $origin,
        ?int $radiusMiles,
        ?string $sport,
        ?string $age,
        int $limit,
    ): array {
        $sport = $sport !== null && $sport !== '' ? strtolower($sport) : null;
        $age = $age !== null && $age !== '' ? $age : null;

        $rows = $requests->map(function (SessionRequest $session) use ($origin) {
            $location = $session->location;
            // A request for an area is placed at the town until the coach sets the field.
            $place = $location ?? $session->town;
            $distance = ($origin && $place)
                ? $place->distanceMilesFrom($origin['lat'], $origin['lng'])
                : null;
            $players = $session->activePlayerCount();
            $capacity = $session->capacity();
            $looking = $capacity === null ? null : max(0, $capacity - $players);
            $areaOnly = ! $location && $session->town_id;

            return [
                'id' => $session->id,
                'kind' => 'request',
                'category' => 'request',
                'requested' => true,
                'reference' => $session->reference,
                'title' => $session->session_type ?: 'Requested session',
                'coach_name' => $session->hostCoach?->display_name,
                'sport' => $session->sport ?: null,
                'sports' => $session->sport ? [$session->sport] : [],
                'age_range' => $session->age_range,
                'location_name' => $location?->name
                    ?? ($areaOnly ? ($session->town?->name ?? $session->location_city).' area' : ($session->location_name ?: 'Field TBD')),
                'location_area' => $location?->area ?? ($areaOnly ? 'coach confirms the field' : $session->location_city),
                'date' => $session->session_date?->toDateString(),
                'date_label' => $session->session_date?->format('D, M j') ?? 'Flexible date',
                'time_label' => $session->publicTimeLabel(),
                'price' => null,
                'price_label' => $session->priceLabel() ?: 'Budget flexible',
                'price_is_set' => $session->price_per_player !== null,
                'booked_count' => $players,
                'max_players' => $session->capacity(),
                'spots_remaining' => $looking,
                'full' => $session->isFull(),
                'joinable' => false,
                'capacity_label' => $session->playersLabel(),
                'distance_miles' => $distance,
                'share_url' => null,
                'book_url' => route('request-session'),
                'view_url' => $this->requestViewUrl($session),
                'view_label' => auth()->user()?->isCoach()
                    ? ($session->status === 'open' ? 'View & accept' : 'View request')
                    : 'View & join',
                'status_label' => $session->publicStatusLabel(),
                'urgent' => $session->isUrgent(),
                'sort_key' => ($session->session_date?->toDateString() ?? '9999').'|'.substr((string) ($session->session_time ?? '99:99'), 0, 5),
            ];
        });

        return $this->applyCommonFilters($rows, $origin, $radiusMiles, $sport, $age, $limit);
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array{lat:float,lng:float}|null  $origin
     * @return list<array<string, mixed>>
     */
    private function applyCommonFilters(
        Collection $rows,
        ?array $origin,
        ?int $radiusMiles,
        ?string $sport,
        ?string $age,
        int $limit,
    ): array {
        if ($sport) {
            $rows = $rows->filter(function (array $row) use ($sport) {
                $sports = array_map('strtolower', $row['sports'] ?? []);
                $primary = strtolower((string) ($row['sport'] ?? ''));

                return $primary === $sport || in_array($sport, $sports, true);
            })->values();
        }

        if ($age) {
            $rows = $rows->filter(function (array $row) use ($age) {
                $range = strtolower((string) ($row['age_range'] ?? ''));
                if ($range === '') {
                    return true;
                }

                return str_contains($range, strtolower($age))
                    || $this->ageRangesOverlap($range, $age);
            })->values();
        }

        if ($origin) {
            $near = $rows
                ->filter(fn (array $row) => $row['distance_miles'] !== null
                    && ($radiusMiles === null || $row['distance_miles'] <= $radiusMiles))
                ->sortBy([
                    ['distance_miles', 'asc'],
                    ['sort_key', 'asc'],
                ]);
            // Fields a coach typed in have no map position yet. Show them after the nearby ones
            // instead of hiding them.
            $unplaced = $rows->filter(fn (array $row) => $row['distance_miles'] === null)->sortBy('sort_key');
            $rows = $near->concat($unplaced)->values();
        } else {
            $rows = $rows->sortBy('sort_key')->values();
        }

        return $rows->take($limit)->values()->all();
    }

    /**
     * Coaches go to their request inbox (to accept); everyone else to the public
     * request page to join.
     */
    private function requestViewUrl(SessionRequest $session): string
    {
        $user = auth()->user();

        if ($user?->isCoach()) {
            return route('coach.dashboard', ['requests' => 'open', 'request' => $session->reference]);
        }

        return route('open-session-request', $session->reference);
    }

    /**
     * Numeric overlap between ranges like "Ages 10-16", "11-13" or "U12".
     */
    private function ageRangesOverlap(string $haystack, string $needle): bool
    {
        if (str_contains($haystack, 'all') || str_contains(strtolower($needle), 'all')) {
            return true;
        }

        $a = $this->parseAgeRange($haystack);
        $b = $this->parseAgeRange($needle);
        if (! $a || ! $b) {
            return false;
        }

        return $a[0] <= $b[1] && $b[0] <= $a[1];
    }

    /**
     * @return array{0:int,1:int}|null
     */
    private function parseAgeRange(string $value): ?array
    {
        if (preg_match('/(\d{1,2})\s*(?:-|–|to)\s*(\d{1,2})/i', $value, $m)) {
            return [min((int) $m[1], (int) $m[2]), max((int) $m[1], (int) $m[2])];
        }

        // Request age groups: "U11, U12" or "U10, Adult". Each U-group covers its two
        // ages (U12 = 11–12); the list spans from the youngest to the oldest group.
        preg_match_all('/\bu\s*(\d{1,2})\b/i', $value, $groups);
        $bounds = array_map(fn ($n) => [max(0, (int) $n - 1), (int) $n], $groups[1] ?? []);
        if (stripos($value, 'adult') !== false) {
            $bounds[] = [18, 99];
        }
        if ($bounds !== []) {
            return [min(array_column($bounds, 0)), max(array_column($bounds, 1))];
        }

        if (preg_match('/(\d{1,2})\s*\+/', $value, $m)) {
            return [(int) $m[1], 99];
        }

        if (preg_match('/(\d{1,2})/', $value, $m)) {
            return [(int) $m[1], (int) $m[1]];
        }

        return null;
    }
}
