<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

class Coach extends Model
{
    /** @use HasFactory<\Database\Factories\CoachFactory> */
    use HasFactory;

    public const SPECIALTIES = [
        '1-on-1 / Private Training',
        'Small Group Training',
        'Group Training',
        'Team Training',
        'Camps / Clinics',
        'Speed & Agility',
        // Legacy labels still accepted on existing profiles
        'Private Soccer Training',
        'Small Group Soccer',
        '1-on-1 Skills',
        'Futsal',
        'Performance & Speed',
        'Youth Development',
        'Clinics & Camps',
    ];

    /** Options shown on Become a Coach / profile pickers */
    public const SPECIALTY_OPTIONS = [
        '1-on-1 / Private Training',
        'Small Group Training',
        'Group Training',
        'Team Training',
        'Camps / Clinics',
        'Speed & Agility',
    ];

    /** Old plan labels (the plan column). Billing now uses subscription_plan; see PAID_PLANS. */
    public const PLANS = [
        'founding' => 'Founding Coach — Free',
        'trial' => 'Free Trial',
        'standard' => 'Standard Plan',
        'plus' => 'Plus (legacy)',
        'premium' => 'Premium Plan',
    ];

    public const EXPERIENCE_OPTIONS = [
        '1-3 years',
        '4-5 years',
        '6-7 years',
        '8+ years',
    ];

    public const AGE_OPTIONS = [
        'Ages 5-10',
        'Ages 6-12',
        'Ages 8-14',
        'Ages 10-16',
        'Ages 12-18',
        'All ages',
    ];

    protected $fillable = [
        'user_id',
        'location_id',
        'display_name',
        'slug',
        'specialty',
        'specialties',
        'custom_services',
        'sport',
        'sports',
        'experience',
        'ages',
        'status',
        'plan',
        'stripe_account_id',
        'stripe_charges_enabled',
        'stripe_payouts_enabled',
        'stripe_details_submitted',
        'stripe_onboarded_at',
        'rate',
        'group_rate',
        'max_group_size',
        'buffer_minutes',
        'rating',
        'reviews_count',
        'photo_path',
        'photo_zoom',
        'photo_focus_x',
        'photo_focus_y',
        'photo_width',
        'photo_height',
        'bio',
        'languages_spoken',
        'coaching_philosophy',
        'credentials',
        'approval_status',
        'background_check_status',
        'background_check_provider',
        'background_check_date',
        'payment_instructions',
        'verified_at',
        'approved_at',
        'last_active_at',
    ];

    protected function casts(): array
    {
        return [
            'rate' => 'decimal:2',
            'group_rate' => 'decimal:2',
            'background_check_date' => 'date',
            'max_group_size' => 'integer',
            'buffer_minutes' => 'integer',
            'rating' => 'decimal:1',
            'credentials' => 'array',
            'sports' => 'array',
            'specialties' => 'array',
            'custom_services' => 'array',
            'stripe_charges_enabled' => 'boolean',
            'stripe_payouts_enabled' => 'boolean',
            'stripe_details_submitted' => 'boolean',
            'stripe_onboarded_at' => 'datetime',
            'verified_at' => 'datetime',
            'approved_at' => 'datetime',
            'founding_coach_at' => 'datetime',
            'trial_ends_at' => 'datetime',
            'trial_reminder_sent_at' => 'datetime',
            'subscription_ends_at' => 'datetime',
            'subscription_cancel_at_period_end' => 'boolean',
            'last_active_at' => 'datetime',
            'photo_zoom' => 'float',
            'photo_focus_x' => 'float',
            'photo_focus_y' => 'float',
            'photo_width' => 'integer',
            'photo_height' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Coach $coach) {
            if (! filled($coach->slug) && filled($coach->display_name)) {
                $coach->slug = static::uniqueSlugFromName($coach->display_name);
            }

            $coach->trial_ends_at ??= static::newCoachTrialEndsAt();
        });

        static::updating(function (Coach $coach) {
            if ($coach->isDirty('display_name') && filled($coach->display_name)) {
                $coach->slug = static::uniqueSlugFromName($coach->display_name, $coach->id);
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'slug';
    }

    public function resolveRouteBinding($value, $field = null)
    {
        $field ??= $this->getRouteKeyName();

        if ($field === 'id' || ctype_digit((string) $value)) {
            return $this->whereKey($value)->firstOrFail();
        }

        return $this->where($field, $value)->firstOrFail();
    }

    public static function uniqueSlugFromName(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug(trim(preg_replace('/^coach\s+/i', '', $name) ?: $name));
        if ($base === '' || ctype_digit($base)) {
            $base = 'coach'.($base !== '' ? '-'.$base : '');
        }

        $slug = $base;
        $suffix = 2;

        while (
            static::query()
                ->when($ignoreId, fn ($q) => $q->where('id', '!=', $ignoreId))
                ->where('slug', $slug)
                ->exists()
        ) {
            $slug = $base.'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    /**
     * Resolve a coach from a public URL token: slug, short id, or legacy numeric id.
     */
    public static function resolveFromPublicToken(?string $token): ?self
    {
        $token = trim((string) $token);
        if ($token === '') {
            return null;
        }

        if (ctype_digit($token)) {
            return static::query()->whereKey((int) $token)->first();
        }

        $bySlug = static::query()->where('slug', $token)->first();
        if ($bySlug) {
            return $bySlug;
        }

        $id = \App\Support\ShortId::decode($token, 'coach');

        return $id ? static::query()->whereKey($id)->first() : null;
    }

    public function publicToken(): string
    {
        return filled($this->slug)
            ? (string) $this->slug
            : \App\Support\ShortId::encode((int) $this->id, 'coach');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function location(): BelongsTo
    {
        return $this->belongsTo(Location::class);
    }

    /** Towns this coach serves; families find coaches by town. */
    public function towns(): BelongsToMany
    {
        return $this->belongsToMany(Town::class)->orderBy('towns.sort_order')->orderBy('towns.name');
    }

    /** @return list<string> */
    public function townNames(): array
    {
        return $this->towns->pluck('name')->values()->all();
    }

    /** "Temecula · Murrieta", or the primary park's area for a coach not yet placed in a town. */
    public function townLabel(): string
    {
        $names = $this->townNames();

        return $names !== []
            ? implode(' · ', $names)
            : (string) ($this->location?->area ?: ($this->location?->name ?: ''));
    }

    /** The coach ticked this town, or (with no towns ticked yet) their primary park is in it. */
    public function servesTown(Town $town): bool
    {
        if ($this->towns->isNotEmpty()) {
            return $this->towns->contains(fn (Town $t) => (int) $t->id === (int) $town->id);
        }

        $park = Str::lower(trim(($this->location?->name ?? '').' '.($this->location?->area ?? '')));

        return $park !== '' && str_contains($park, Str::lower($town->name));
    }

    /** Nearest of the coach's towns (or primary park) to a point, for "sorted by distance". */
    public function distanceMilesFrom(float $lat, float $lng): ?float
    {
        $distances = $this->towns
            ->map(fn (Town $town) => $town->distanceMilesFrom($lat, $lng))
            ->push($this->location?->distanceMilesFrom($lat, $lng))
            ->filter(fn ($d) => $d !== null);

        return $distances->isEmpty() ? null : (float) $distances->min();
    }

    /** Where to measure "near this coach" from: the primary park, else the first town. */
    public function originPoint(): ?array
    {
        if ($this->location?->hasCoordinates()) {
            return ['lat' => (float) $this->location->latitude, 'lng' => (float) $this->location->longitude];
        }

        $town = $this->towns->first(fn (Town $t) => $t->hasCoordinates());

        return $town ? ['lat' => (float) $town->latitude, 'lng' => (float) $town->longitude] : null;
    }

    public function availabilitySlots(): HasMany
    {
        return $this->hasMany(CoachAvailabilitySlot::class);
    }

    public function timeBlocks(): HasMany
    {
        return $this->hasMany(CoachTimeBlock::class);
    }

    public function groupSessions(): HasMany
    {
        return $this->hasMany(CoachGroupSession::class);
    }

    /** The two paid coach plans (Lee, Dec 15): Standard keeps the profile live, Full Access adds Request a Coach. */
    public const PAID_PLANS = ['standard', 'full'];

    /** @return array{name: string, price: float, stripe_product: string, summary: string} */
    public static function paidPlan(string $plan): array
    {
        return (array) config('coachnow.coach_plans.'.$plan);
    }

    public static function paidPlanName(string $plan): string
    {
        return (string) (self::paidPlan($plan)['name'] ?? ucfirst($plan));
    }

    /** "$15/month" */
    public static function paidPlanPrice(string $plan): string
    {
        return '$'.number_format((float) (self::paidPlan($plan)['price'] ?? 0), 0).'/month';
    }

    /** When a new coach's free Full Access ends, or null when trials are switched off. */
    public static function newCoachTrialEndsAt(): ?Carbon
    {
        $days = (int) config('coachnow.coach_plans.trial_days', 90);

        return $days > 0 ? now()->addDays($days)->endOfDay() : null;
    }

    public static function foundingLimit(): int
    {
        return max(0, (int) config('coachnow.coach_plans.founding_limit', 10));
    }

    /** The coach's 90 free days haven't run out. Nothing is charged during them. */
    public function isOnFreeTrial(): bool
    {
        return $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    /** Paying (or in Stripe's trial before the first charge) for Standard or Full Access, optionally one of them. */
    public function hasPaidPlan(?string $plan = null): bool
    {
        if (! in_array($this->subscription_status, ['active', 'trialing'], true)
            || ! in_array($this->subscription_plan, self::PAID_PLANS, true)) {
            return false;
        }

        if ($this->subscription_ends_at !== null && ! $this->subscription_ends_at->isFuture()) {
            return false;
        }

        return $plan === null || $this->subscription_plan === $plan;
    }

    /** Free for life (Founding Coach) or for a while (admin's complimentary membership). */
    public function hasFreeFullAccess(): bool
    {
        return $this->isFoundingCoach() || (bool) $this->user?->hasComplimentaryMembership();
    }

    /** Everything, including Request a Coach: founding, complimentary, free trial or paying for Full Access. */
    public function hasFullAccess(): bool
    {
        return $this->hasFreeFullAccess() || $this->isOnFreeTrial() || $this->hasPaidPlan('full');
    }

    /** Allowed on Find a Coach and Book Now: Full Access or Standard. */
    public function hasListingAccess(): bool
    {
        return $this->hasFullAccess() || $this->hasPaidPlan('standard');
    }

    /** Families can find and book this coach: live profile and a plan (or trial) that covers it. */
    public function isListed(): bool
    {
        return $this->status === 'active' && $this->hasListingAccess();
    }

    /** Request a Coach: see open requests, get alerts, be chosen by families and accept. */
    public function hasMarketplaceAccess(): bool
    {
        return $this->hasFullAccess();
    }

    /** Coaches families can see. Same rule as isListed(), in SQL. */
    public function scopeListed($query)
    {
        return $query->where('coaches.status', 'active')->where(fn ($q) => $q->hasPlanAccess(self::PAID_PLANS));
    }

    /** Listed coaches who also get Request a Coach. Same rule as hasFullAccess(), in SQL. */
    public function scopeWithFullAccess($query)
    {
        return $query->where('coaches.status', 'active')->where(fn ($q) => $q->hasPlanAccess(['full']));
    }

    /**
     * Founding, free trial, complimentary, or paying for one of these plans (whatever the status).
     *
     * @param  list<string>  $plans
     */
    public function scopeHasPlanAccess($query, array $plans)
    {
        $now = now();

        return $query->whereNotNull('coaches.founding_coach_at')
            ->orWhere('coaches.trial_ends_at', '>', $now)
            ->orWhere(fn ($paid) => $paid->whereIn('coaches.subscription_status', ['active', 'trialing'])
                ->whereIn('coaches.subscription_plan', $plans)
                ->where(fn ($ends) => $ends->whereNull('coaches.subscription_ends_at')->orWhere('coaches.subscription_ends_at', '>', $now)))
            ->orWhereHas('user', fn ($user) => $user->where('membership_complimentary', true)
                ->where(fn ($until) => $until->whereNull('membership_complimentary_until')
                    ->orWhere('membership_complimentary_until', '>=', $now->copy()->startOfDay())));
    }

    /** Founding Coach badge, given by an admin (Lee, Dec 2026). Shown on Find a Coach, the home page and the profile. */
    public function isFoundingCoach(): bool
    {
        return $this->founding_coach_at !== null;
    }

    /** founding, complimentary, full, standard, trial or none (hidden from families). */
    public function membershipKey(): string
    {
        return match (true) {
            $this->isFoundingCoach() => 'founding',
            (bool) $this->user?->hasComplimentaryMembership() => 'complimentary',
            $this->hasPaidPlan('full') => 'full',
            $this->hasPaidPlan('standard') => 'standard',
            $this->isOnFreeTrial() => 'trial',
            default => 'none',
        };
    }

    /** One line for the admin list: "Free trial until Mar 14, 2027", "Standard, renews Jan 18, 2027". */
    public function membershipSummary(): string
    {
        $date = fn (?Carbon $at) => $at?->format('M j, Y');

        return match ($this->membershipKey()) {
            'founding' => 'Founding Coach (free for life)',
            'complimentary' => $this->user->membership_complimentary_until
                ? 'Complimentary until '.$date($this->user->membership_complimentary_until)
                : 'Complimentary (for life)',
            'full', 'standard' => self::paidPlanName((string) $this->subscription_plan)
                .($this->subscription_cancel_at_period_end ? ', ends ' : ', renews ')
                .($date($this->subscription_ends_at) ?? 'monthly'),
            'trial' => 'Free trial until '.$date($this->trial_ends_at),
            default => 'No plan (hidden)'.($this->trial_ends_at ? ' since '.$date($this->trial_ends_at) : ''),
        };
    }

    /**
     * Parents can book a private group on Book Now only when the coach sets a group rate.
     */
    public function offersGroupBooking(): bool
    {
        return $this->group_rate !== null && (int) ($this->max_group_size ?? 0) >= 2;
    }

    /**
     * What a family who booked needs to reach and pay this coach.
     *
     * @return array{name: string, email: ?string, phone: ?string, payment_note: ?string}
     */
    public function contactForFamilies(): array
    {
        return [
            'name' => $this->display_name ?? 'Your coach',
            'email' => $this->user?->email,
            'phone' => $this->user?->phone,
            'payment_note' => filled($this->payment_instructions) ? trim((string) $this->payment_instructions) : null,
        ];
    }

    public function planLabel(): string
    {
        return $this->membershipSummary();
    }

    /**
     * @return list<string>
     */
    public function sportsList(): array
    {
        $list = is_array($this->sports) ? $this->sports : [];
        if ($list === [] && filled($this->sport)) {
            $list = [(string) $this->sport];
        }

        return array_values(array_unique(array_filter(array_map('strval', $list))));
    }

    /** "Soccer · Futsal": shown under the coach's name in listings. */
    public function sportsLabel(): string
    {
        return implode(' · ', $this->sportsList());
    }

    /** The search's sport filter matches any sport the coach offers, not just the first. */
    public function offersSport(string $slug): bool
    {
        $slug = strtolower(trim($slug));

        return $slug === '' || collect($this->sportsList())
            ->contains(fn (string $sport) => User::sportFilterValue($sport) === $slug);
    }

    /**
     * @return list<string>
     */
    public function specialtiesList(): array
    {
        $list = is_array($this->specialties) ? $this->specialties : [];
        if ($list === [] && filled($this->specialty)) {
            $list = [(string) $this->specialty];
        }

        return array_values(array_unique(array_filter(array_map('strval', $list))));
    }

    /**
     * Profile specialty → how parents book it on Book Now.
     *  - private: the coach's open times (1-on-1; multi-date and weekly allowed)
     *  - group:   the coach's open group sessions (+ booking a private group if a group rate is set)
     *  - camp:    open camp / clinic group sessions
     *  - team:    arranged with the coach through Request a Session
     */
    private const SERVICE_MAP = [
        '1-on-1 / Private Training' => ['private', 'private', 'Private / One-on-One Training', 'Private 1-on-1'],
        'Private Soccer Training' => ['private', 'private', 'Private / One-on-One Training', 'Private 1-on-1'],
        '1-on-1 Skills' => ['private', 'private', 'Private / One-on-One Training', 'Private 1-on-1'],
        'Small Group Training' => ['small-group', 'group', 'Small Group Training', 'Small Group'],
        'Small Group Soccer' => ['small-group', 'group', 'Small Group Training', 'Small Group'],
        'Group Training' => ['small-group', 'group', 'Small Group Training', 'Small Group'],
        'Speed & Agility' => ['speed-agility', 'private', 'Speed & Agility', 'Speed & Agility'],
        'Performance & Speed' => ['speed-agility', 'private', 'Speed & Agility', 'Speed & Agility'],
        'Team Training' => ['team', 'team', 'Team Training', 'Team Training'],
        'Camps / Clinics' => ['camps', 'camp', 'Camps & Clinics', 'Camp'],
        'Clinics & Camps' => ['camps', 'camp', 'Camps & Clinics', 'Camp'],
    ];

    /**
     * Training services parents can choose on Book Now, from the coach's specialties plus
     * any custom services. Private 1-on-1 is the fallback when nothing is set.
     *
     * @return list<array{key: string, label: string, kind: string, session_type: string}>
     */
    public function bookableServices(): array
    {
        $services = [];
        foreach ($this->specialtiesList() as $specialty) {
            [$key, $kind, $label, $type] = self::SERVICE_MAP[$specialty]
                ?? [Str::slug($specialty), 'private', $specialty, $specialty];
            $services[$key] ??= compact('key', 'label', 'kind') + ['session_type' => $type];
        }

        foreach ($this->customServicesList() as $custom) {
            $key = 'custom-'.Str::slug($custom);
            $services[$key] ??= ['key' => $key, 'label' => $custom, 'kind' => 'private', 'session_type' => $custom];
        }

        if ($services === []) {
            $services['private'] = ['key' => 'private', 'label' => 'Private / One-on-One Training', 'kind' => 'private', 'session_type' => 'Private 1-on-1'];
        }

        // Private first, team last — the order parents usually look for them.
        $order = ['private' => 0, 'group' => 1, 'camp' => 2, 'team' => 3];

        return collect($services)->sortBy(fn ($s) => $order[$s['kind']] ?? 1)->values()->all();
    }

    /**
     * Session types a parent may book with this coach on Book Now (1-on-1-style services).
     *
     * @return list<string>
     */
    public function bookableSessionTypes(): array
    {
        return collect($this->bookableServices())
            ->where('kind', 'private')
            ->pluck('session_type')
            ->push('Private 1-on-1')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * The service a parent picked, if this coach offers it; otherwise Private 1-on-1.
     */
    public function resolveSessionType(?string $requested): string
    {
        $requested = trim((string) $requested);

        return in_array($requested, $this->bookableSessionTypes(), true) ? $requested : 'Private 1-on-1';
    }

    /**
     * @return list<string>
     */
    public function customServicesList(): array
    {
        $list = is_array($this->custom_services) ? $this->custom_services : [];

        return array_values(array_unique(array_filter(array_map(fn ($s) => trim((string) $s), $list))));
    }

    /**
     * @param  list<string>  $sports
     * @param  list<string>  $specialties
     */
    public function syncSportsAndSpecialties(array $sports, array $specialties): void
    {
        $sports = array_values(array_unique(array_filter(array_map('strval', $sports))));
        $specialties = array_values(array_unique(array_filter(array_map('strval', $specialties))));

        $this->forceFill([
            'sports' => $sports,
            'specialties' => $specialties,
            'sport' => $sports[0] ?? $this->sport,
            'specialty' => $specialties[0] ?? $this->specialty,
        ])->save();
    }

    public function isCoachNowVerified(): bool
    {
        return $this->verified_at !== null;
    }

    /**
     * A screening provider confirmed this coach. Needs the provider and date, so the badge
     * can't appear from a status alone.
     */
    public function hasVerifiedBackgroundCheck(): bool
    {
        return $this->background_check_status === 'clear'
            && filled($this->background_check_provider)
            && $this->background_check_date !== null;
    }

    public function backgroundCheckSummary(): ?string
    {
        if (! $this->hasVerifiedBackgroundCheck()) {
            return null;
        }

        return $this->background_check_provider.' · checked '.$this->background_check_date->format('M j, Y');
    }

    public function isCoachNowApproved(): bool
    {
        return ($this->approval_status ?? 'none') === 'approved' && $this->approved_at !== null;
    }

    /**
     * @return list<array{type:string,label:string,issuer:?string,expires_at:?string}>
     */
    public function credentialList(): array
    {
        $raw = $this->credentials;
        if (! is_array($raw)) {
            return [];
        }

        return array_values(array_filter(array_map(function ($row) {
            if (! is_array($row) || empty($row['label'])) {
                return null;
            }

            return [
                'type' => (string) ($row['type'] ?? 'other'),
                'label' => (string) $row['label'],
                'issuer' => isset($row['issuer']) ? (string) $row['issuer'] : null,
                'expires_at' => isset($row['expires_at']) ? (string) $row['expires_at'] : null,
            ];
        }, $raw)));
    }

    public function hasCredentialType(string $type): bool
    {
        foreach ($this->credentialList() as $row) {
            if (strcasecmp($row['type'], $type) === 0) {
                return true;
            }
        }

        return false;
    }

    public function shouldFlagForApprovalReview(): bool
    {
        if (in_array($this->approval_status, ['approved', 'flagged'], true)) {
            return false;
        }

        $ratingOk = (float) $this->rating >= 4.5;
        $activeRecently = $this->last_active_at
            && $this->last_active_at->gte(now()->subDays(30));

        return $ratingOk && (bool) $activeRecently;
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(Booking::class);
    }

    public function requestedSessions(): HasMany
    {
        return $this->hasMany(SessionRequest::class, 'requested_coach_id');
    }

    public function hostedSessions(): HasMany
    {
        return $this->hasMany(SessionRequest::class, 'host_coach_id');
    }

    public function sharedVideos(): HasMany
    {
        return $this->hasMany(SharedVideo::class);
    }

    public function photoUrl(): string
    {
        $path = $this->photo_path ?: 'assets/Rectangle 8.png';

        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return $path;
        }

        if (str_starts_with($path, 'assets/')) {
            return asset($path);
        }

        return route('media.show', ['path' => ltrim(str_replace('\\', '/', $path), '/')], absolute: true);
    }

    public const PHOTO_ZOOM_MIN = 0.3;

    public const PHOTO_ZOOM_MAX = 3.0;

    /** Faces sit in the top part of most photos, so frames lean upward until the coach picks a spot. */
    public const PHOTO_FOCUS_DEFAULT_X = 50.0;

    public const PHOTO_FOCUS_DEFAULT_Y = 25.0;

    /**
     * How the photo sits in any frame: zoom (1 = just fills the frame, lower shows more of the
     * photo), focus point in percent, and the photo's width / height ratio.
     *
     * @return array{url: string, ratio: float, zoom: float, x: float, y: float}
     */
    public function photoFrame(): array
    {
        $zoom = (float) ($this->photo_zoom ?? 1.0);
        $x = (float) ($this->photo_focus_x ?? self::PHOTO_FOCUS_DEFAULT_X);
        $y = (float) ($this->photo_focus_y ?? self::PHOTO_FOCUS_DEFAULT_Y);

        return [
            'url' => $this->photoUrl(),
            'ratio' => $this->photoRatio(),
            'zoom' => round(min(self::PHOTO_ZOOM_MAX, max(self::PHOTO_ZOOM_MIN, $zoom)), 2),
            'x' => round(min(100, max(0, $x)), 2),
            'y' => round(min(100, max(0, $y)), 2),
        ];
    }

    /**
     * Width / height of the current photo. Older uploads are measured once and remembered.
     */
    public function photoRatio(): float
    {
        if (! $this->photo_width || ! $this->photo_height) {
            $this->rememberPhotoSize();
        }

        return $this->photo_width && $this->photo_height
            ? round($this->photo_width / $this->photo_height, 4)
            : 1.0;
    }

    /**
     * Reads the photo's pixel size from disk and stores it (quietly, without touching updated_at).
     */
    public function rememberPhotoSize(): void
    {
        $path = (string) ($this->photo_path ?: 'assets/Rectangle 8.png');
        if (str_starts_with($path, 'http://') || str_starts_with($path, 'https://')) {
            return;
        }

        $file = str_starts_with($path, 'assets/')
            ? public_path($path)
            : Storage::disk('public')->path($path);
        $size = is_file($file) ? @getimagesize($file) : false;
        if (! $size || $size[0] < 1 || $size[1] < 1) {
            return;
        }

        [$width, $height] = [(int) $size[0], (int) $size[1]];
        // Phone photos are often stored sideways with an EXIF turn that browsers apply when showing them.
        if (($size[2] ?? null) === IMAGETYPE_JPEG && function_exists('exif_read_data')) {
            $exif = @exif_read_data($file);
            if (in_array((int) ($exif['Orientation'] ?? 1), [5, 6, 7, 8], true)) {
                [$width, $height] = [$height, $width];
            }
        }

        $this->photo_width = min(65535, $width);
        $this->photo_height = min(65535, $height);

        if ($this->exists && $this->photo_path) {
            static::query()->whereKey($this->getKey())->toBase()
                ->update(['photo_width' => $this->photo_width, 'photo_height' => $this->photo_height]);
            $this->syncOriginalAttributes(['photo_width', 'photo_height']);
        }
    }

    public function roleLabel(): string
    {
        $specialties = $this->specialtiesList();
        $specialty = trim((string) ($specialties[0] ?? $this->specialty));

        if ($specialty === '') {
            $sports = $this->sportsList();
            $sport = trim((string) ($sports[0] ?? $this->sport));

            return $sport !== '' ? $sport.' Coach' : 'Coach';
        }

        if (str_contains(strtolower($specialty), 'coach')) {
            return $specialty;
        }

        return $specialty;
    }

    public function shortName(): string
    {
        $name = trim((string) $this->display_name);
        $stripped = trim((string) preg_replace('/^coach\s+/i', '', $name));

        return $stripped !== '' ? $stripped : ($name !== '' ? $name : 'Coach');
    }

    public function experienceHighlight(): string
    {
        $experience = trim((string) $this->experience);

        if (preg_match('/(\d+\+)/', $experience, $match)) {
            return $match[1];
        }

        if (preg_match('/(\d+)/', $experience, $match)) {
            return $match[1].'+';
        }

        return $experience !== '' ? $experience : '—';
    }

    public function privateRate(): int
    {
        return max(0, (int) round((float) $this->rate));
    }

    /**
     * Stars only come from real reviews. Until a coach has some, the site says "New coach"
     * instead of showing a rating nobody gave.
     */
    public function hasReviews(): bool
    {
        return (int) $this->reviews_count > 0 && (float) $this->rating > 0;
    }

    /** "4.8", or null for a coach with no reviews yet. */
    public function ratingLabel(): ?string
    {
        return $this->hasReviews() ? number_format((float) $this->rating, 1) : null;
    }

    /** The per-player group price the coach set, or null if they haven't set one. */
    public function groupRate(): ?int
    {
        return $this->offersGroupBooking() ? max(0, (int) round((float) $this->group_rate)) : null;
    }

    /**
     * The Services & Pricing cards on the public profile, built only from what the coach set:
     * the services they ticked, their rate, group rate per player, max group size, and the
     * lengths of their weekly times. Anything they haven't set is left out, never made up.
     *
     * @param  iterable<object{duration_minutes: int|null}>  $weeklyTimes
     * @return list<array{key: string, kind: string, label: string, blurb: string, price: ?int, unit: string, athletes: ?string, duration: ?string}>
     */
    public function publicServiceCards(iterable $weeklyTimes = []): array
    {
        $lengths = collect($weeklyTimes)->pluck('duration_minutes')->filter()->map(fn ($m) => (int) $m)->unique()->sort()->values();
        $duration = match ($lengths->count()) {
            0 => null,
            1 => $lengths[0].' min',
            default => $lengths->first().'–'.$lengths->last().' min',
        };
        $maxGroup = max(2, (int) ($this->max_group_size ?? 6));

        return collect($this->bookableServices())->map(function (array $service) use ($duration, $maxGroup) {
            $card = $service + ['price' => null, 'unit' => '', 'athletes' => null, 'duration' => null];

            return match ($service['kind']) {
                'group' => array_merge($card, [
                    'blurb' => 'Small group sessions focused on skill development, teamwork and game awareness.',
                    'price' => $this->groupRate(),
                    'unit' => 'per player',
                    'athletes' => "2–{$maxGroup} athletes",
                    'duration' => $duration,
                ]),
                'team' => array_merge($card, [
                    'blurb' => 'Training for whole teams. Contact the coach about dates and pricing.',
                ]),
                'camp' => array_merge($card, [
                    'blurb' => 'Camps and clinics on set dates. See the dates and prices on Book Now.',
                ]),
                default => array_merge($card, [
                    'blurb' => match ($service['key']) {
                        'private' => '1-on-1 personalized training designed around your goals and skill level.',
                        'speed-agility' => '1-on-1 speed, agility and footwork training.',
                        default => '1-on-1 training with the coach.',
                    },
                    'price' => $this->privateRate() > 0 ? $this->privateRate() : null,
                    'unit' => 'per session',
                    'athletes' => '1 athlete',
                    'duration' => $duration,
                ]),
            };
        })->values()->all();
    }

    /**
     * True when new coaches wait for an admin before going live (off by default since Dec 2026).
     */
    public static function approvalRequired(): bool
    {
        return (bool) config('coachnow.coaches.require_approval', false);
    }

    /**
     * Puts a pending coach live on Find a Coach once their profile has everything an admin needs
     * to publish it. Paused coaches stay paused: only an admin brings them back.
     */
    public function publishIfReady(): bool
    {
        if ($this->status !== 'pending' || self::approvalRequired()) {
            return false;
        }

        $this->loadMissing('towns');
        if (! $this->isReadyForListing()) {
            return false;
        }

        $this->forceFill(['status' => 'active'])->save();

        return true;
    }

    public function isProfileComplete(): bool
    {
        return $this->isReadyForListing()
            && filled($this->photo_path)
            && ! str_starts_with((string) $this->photo_path, 'assets/Rectangle');
    }

    /**
     * Minimum fields required before an admin can publish the coach on Find a Coach.
     */
    public function isReadyForListing(): bool
    {
        return filled($this->display_name)
            && $this->sportsList() !== []
            && $this->specialtiesList() !== []
            && filled($this->experience)
            && filled($this->ages)
            && $this->towns->isNotEmpty()
            && $this->rate !== null;
    }

    /**
     * @return list<string>
     */
    public function missingProfileFields(): array
    {
        $missing = [];

        if (! filled($this->display_name)) {
            $missing[] = 'Display name';
        }
        if ($this->sportsList() === []) {
            $missing[] = 'Sport';
        }
        if ($this->specialtiesList() === []) {
            $missing[] = 'Specialty';
        }
        if (! filled($this->experience)) {
            $missing[] = 'Experience';
        }
        if (! filled($this->ages)) {
            $missing[] = 'Ages you train';
        }
        if ($this->towns->isEmpty()) {
            $missing[] = 'Towns you coach in';
        }
        if ($this->rate === null) {
            $missing[] = 'Session rate';
        }
        if (! filled($this->photo_path) || str_starts_with((string) $this->photo_path, 'assets/Rectangle')) {
            $missing[] = 'Profile photo';
        }

        return $missing;
    }

    /**
     * @return list<string>
     */
    public function missingListingFields(): array
    {
        return array_values(array_filter(
            $this->missingProfileFields(),
            fn (string $field) => $field !== 'Profile photo'
        ));
    }

    /**
     * Tags used by Find a Coach client-side age filters.
     */
    public function ageFilterTags(): string
    {
        $ages = strtolower((string) $this->ages);

        if ($ages === '' || str_contains($ages, 'all')) {
            return 'youth-5-8 youth-9-12 teen adult';
        }

        $tags = [];
        if (preg_match('/\b([5-8])\b/', $ages) || str_contains($ages, '5-') || str_contains($ages, '5–')) {
            $tags[] = 'youth-5-8';
        }
        if (preg_match('/\b(9|10|11|12)\b/', $ages) || str_contains($ages, '6-12') || str_contains($ages, '6–12') || str_contains($ages, '8-14') || str_contains($ages, '8–14')) {
            $tags[] = 'youth-9-12';
        }
        if (preg_match('/\b(1[3-7]|teen)\b/', $ages) || str_contains($ages, '10-16') || str_contains($ages, '10–16') || str_contains($ages, '12-18') || str_contains($ages, '12–18')) {
            $tags[] = 'teen';
        }
        if (str_contains($ages, 'adult') || str_contains($ages, '18')) {
            $tags[] = 'adult';
        }

        return $tags === [] ? 'youth-5-8 youth-9-12 teen' : implode(' ', array_unique($tags));
    }

    /**
     * Occupied 60-minute windows from bookings and hosted/targeted requests.
     * Coaches do not publish open slots — this is the real busy data.
     *
     * @param  list<int>  $coachIds
     * @return array<int, list<array{date:string,time:?string,minutes:int}>>
     */
    /**
     * Busy windows (bookings, hosted requests, personal blocks) per coach.
     * Defaults to the next 21 days; Book Now passes the exact range it shows.
     */
    public static function occupancyByCoachIds($coachIds, ?Carbon $fromDate = null, ?Carbon $toDate = null): array
    {
        $ids = collect($coachIds)->map(fn ($id) => (int) $id)->filter()->unique()->values();
        if ($ids->isEmpty()) {
            return [];
        }

        $from = ($fromDate ?? now())->toDateString();
        $to = ($toDate ?? now()->addDays(21))->toDateString();
        $rows = [];

        $bookings = Booking::query()
            ->whereIn('coach_id', $ids)
            ->where('status', '!=', 'cancelled')
            ->whereDate('session_date', '>=', $from)
            ->whereDate('session_date', '<=', $to)
            ->with(['groupSession:id,status,max_players,is_public'])
            ->get(['coach_id', 'session_date', 'session_time', 'duration_minutes', 'group_session_id']);

        foreach ($bookings as $booking) {
            // Public groups with spots stay visible on Book Now — don't mark exclusive busy.
            // Private groups block the coach's time like any booking.
            if ($booking->group_session_id) {
                $group = $booking->groupSession;
                if ($group && $group->is_public && $group->status === 'open' && $group->spotsRemaining() > 0) {
                    continue;
                }
            }

            $rows[$booking->coach_id][] = [
                'date' => optional($booking->session_date)->toDateString(),
                'time' => $booking->session_time ? substr((string) $booking->session_time, 0, 5) : null,
                'minutes' => (int) ($booking->duration_minutes ?: 60),
            ];
        }

        $requests = SessionRequest::query()
            ->whereIn('status', ['open', 'hosted', 'awaiting_deposit', 'confirmed'])
            ->whereDate('session_date', '>=', $from)
            ->whereDate('session_date', '<=', $to)
            ->where(function ($query) use ($ids) {
                $query->whereIn('host_coach_id', $ids)
                    ->orWhereIn('requested_coach_id', $ids);
            })
            ->get(['host_coach_id', 'requested_coach_id', 'session_date', 'session_time']);

        foreach ($requests as $request) {
            $coachId = $request->host_coach_id ?: $request->requested_coach_id;
            if (! $coachId || ! $ids->contains((int) $coachId)) {
                continue;
            }

            $rows[$coachId][] = [
                'date' => optional($request->session_date)->toDateString(),
                'time' => $request->session_time ? substr((string) $request->session_time, 0, 5) : null,
                'minutes' => 60,
            ];
        }

        $personalBlocks = CoachTimeBlock::query()
            ->whereIn('coach_id', $ids)
            ->whereDate('block_date', '>=', $from)
            ->whereDate('block_date', '<=', $to)
            ->get(['coach_id', 'block_date', 'start_time', 'end_time']);

        foreach ($personalBlocks as $block) {
            $start = Carbon::parse($block->start_time);
            $end = Carbon::parse($block->end_time);
            $minutes = max(15, (int) $start->diffInMinutes($end));

            $rows[$block->coach_id][] = [
                'date' => optional($block->block_date)->toDateString(),
                'time' => $start->format('H:i'),
                'minutes' => $minutes,
            ];
        }

        return $rows;
    }

    public function deleteStoredPhoto(): void
    {
        $path = (string) $this->photo_path;

        if ($path === '' || str_starts_with($path, 'assets/') || str_starts_with($path, 'http')) {
            return;
        }

        Storage::disk('public')->delete($path);
    }
}
