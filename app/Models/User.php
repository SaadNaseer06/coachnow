<?php

namespace App\Models;

use App\Services\AppMailer;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLE_ADMIN = 'admin';

    public const ROLE_COACH = 'coach';

    public const ROLE_ATHLETE = 'athlete';

    /**
     * @var list<string>
     */
    public const SPORTS = [
        'Soccer',
        'Futsal',
        'Basketball',
        'Baseball',
        'Softball',
        'Tennis',
        'Golf',
        'American Football',
        'Volleyball',
        'Swimming',
        'Pickleball',
        'Performance & Speed',
        'Gym / Personal Training',
    ];

    public static function sportFilterValue(?string $sport): string
    {
        $sport = strtolower(trim((string) $sport));

        if ($sport === '') {
            return '';
        }

        if (str_contains($sport, 'performance') || str_contains($sport, 'speed')) {
            return 'fitness';
        }

        return Str::slug($sport);
    }

    /**
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'email',
        'password',
        'role',
        'phone',
        'sms_opt_in',
        'sms_opt_in_at',
        'stripe_customer_id',
        'stripe_subscription_id',
        'subscription_status',
        'subscription_ends_at',
        'subscription_cancel_at_period_end',
        'sport',
        'preferred_town_id',
        'request_alerts',
    ];

    /**
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'subscription_ends_at' => 'datetime',
            'subscription_cancel_at_period_end' => 'boolean',
            'trial_ends_at' => 'datetime',
            'membership_complimentary' => 'boolean',
            'membership_complimentary_until' => 'date',
            'last_login_at' => 'datetime',
            'sms_opt_in' => 'boolean',
            'sms_opt_in_at' => 'datetime',
            'request_alerts' => 'boolean',
        ];
    }

    /**
     * Family membership benefits are on: complimentary, paid, or still in the free trial.
     */
    public function hasActiveSubscription(): bool
    {
        return $this->isComplimentaryMember() || $this->hasPaidMembership() || $this->isOnFreeTrial();
    }

    /**
     * A Stripe membership (active or trialing) whose current period hasn't ended. One cancelled
     * "at period end" stays active until that date.
     */
    public function hasPaidMembership(): bool
    {
        if (! in_array($this->subscription_status, ['active', 'trialing'], true)) {
            return false;
        }

        return $this->subscription_ends_at === null || $this->subscription_ends_at->isFuture();
    }

    /** The family's free 90 days (from sign-up) haven't run out. Nothing is charged during them. */
    public function isOnFreeTrial(): bool
    {
        return $this->isAthlete() && $this->trial_ends_at !== null && $this->trial_ends_at->isFuture();
    }

    /** Free trial only: no paid or complimentary membership behind it. */
    public function isOnlyOnFreeTrial(): bool
    {
        return $this->isOnFreeTrial() && ! $this->hasPaidMembership() && ! $this->isComplimentaryMember();
    }

    /** When a new family's free trial ends, or null when trials are switched off. */
    public static function newFamilyTrialEndsAt(): ?\Illuminate\Support\Carbon
    {
        $days = (int) config('coachnow.subscription.trial_days', 90);

        return $days > 0 ? now()->addDays($days)->endOfDay() : null;
    }

    /** Family membership given free by an admin: never billed. Lasts until its end date, or for life. */
    public function isComplimentaryMember(): bool
    {
        return $this->isAthlete() && $this->hasComplimentaryMembership();
    }

    /**
     * An admin gave this account (family or coach) a free membership that hasn't run out.
     * No end date means a lifetime membership.
     */
    public function hasComplimentaryMembership(): bool
    {
        if (! $this->membership_complimentary) {
            return false;
        }

        return $this->membership_complimentary_until === null
            || $this->membership_complimentary_until->greaterThanOrEqualTo(now()->startOfDay());
    }

    /** "Lifetime" or "until Feb 13, 2027", for the admin lists. */
    public function complimentaryMembershipLabel(): string
    {
        return $this->membership_complimentary_until === null
            ? 'Lifetime'
            : 'until '.$this->membership_complimentary_until->format('M j, Y');
    }

    /**
     * Member-only features (booking Open Group Sessions, coach reports). Can be switched off
     * with COACHNOW_GATE_MEMBER_FEATURES=false while testing.
     */
    public function hasMemberAccess(): bool
    {
        return ! config('coachnow.subscription.gate_features', true) || $this->hasActiveSubscription();
    }

    /** The per-session CoachNear booking fee, if one is set. Removed (0) since December 2026. */
    public static function bookingFee(): float
    {
        return max(0.0, (float) config('coachnow.payments.convenience_fee', 0));
    }

    /**
     * CoachNear fee per session booked: none while the fee is off, and never for members.
     */
    public static function convenienceFeeFor(?self $user): float
    {
        if (self::bookingFee() <= 0 || $user?->hasActiveSubscription() || self::feeWaivedUntil()) {
            return 0.0;
        }

        return self::bookingFee();
    }

    /**
     * CoachNear's own email instead of Laravel's default one.
     */
    public function sendPasswordResetNotification($token): void
    {
        app(AppMailer::class)->sendPasswordReset($this, (string) $token);
    }

    /**
     * The launch offer's last day while it's running, otherwise null. Decided by when the
     * booking is made, not when the session takes place.
     */
    public static function feeWaivedUntil(): ?\Illuminate\Support\Carbon
    {
        $until = config('coachnow.payments.fee_waived_until');
        if (blank($until) || self::bookingFee() <= 0) {
            return null;
        }

        $end = \Illuminate\Support\Carbon::parse((string) $until, config('app.timezone'))->endOfDay();

        return now()->lte($end) ? $end : null;
    }

    /** "$2 booking fee waived through February 28", or null when there's no offer. */
    public static function feeWaiverLine(): ?string
    {
        $until = self::feeWaivedUntil();

        return $until ? '$'.number_format(self::bookingFee(), 0).' booking fee waived through '.$until->format('F j') : null;
    }

    /**
     * The phone number in the +1XXXXXXXXXX form texts need, or null. CoachNear's
     * toll-free number can only text US and Canadian numbers.
     */
    public static function textableNumber(?string $phone): ?string
    {
        $digits = preg_replace('/\D/', '', (string) $phone);

        if (strlen($digits) === 11 && str_starts_with($digits, '1')) {
            $digits = substr($digits, 1);
        }

        // US/Canada: 10 digits, area code and exchange can't start with 0 or 1.
        if (strlen($digits) !== 10 || ! preg_match('/^[2-9]\d{2}[2-9]\d{6}$/', $digits)) {
            return null;
        }

        return '+1'.$digits;
    }

    public function smsNumber(): ?string
    {
        return self::textableNumber($this->phone);
    }

    protected static function booted(): void
    {
        static::deleted(fn (User $user) => $user->deleteStoredPhoto());
    }

    /** The player's own photo. Only they can open it, so the link needs their login. */
    public function photoUrl(): ?string
    {
        if (blank($this->photo_path)) {
            return null;
        }

        return route('account.photo.show', ['v' => substr(md5((string) $this->photo_path), 0, 8)]);
    }

    public function deleteStoredPhoto(): void
    {
        if (filled($this->photo_path)) {
            Storage::disk('local')->delete($this->photo_path);
        }
    }

    /** Text alerts are part of the Family membership; coaches get them only when switched on. */
    public function canGetTextAlerts(): bool
    {
        return match (true) {
            $this->isAthlete() => $this->hasActiveSubscription(),
            $this->isCoach() => (bool) config('coachnow.sms.coaches', false),
            default => false,
        };
    }

    public function wantsTexts(): bool
    {
        return $this->sms_opt_in && $this->smsNumber() !== null && $this->canGetTextAlerts();
    }

    public function isAdmin(): bool
    {
        return $this->role === self::ROLE_ADMIN;
    }

    public function isCoach(): bool
    {
        return $this->role === self::ROLE_COACH;
    }

    public function isAthlete(): bool
    {
        return $this->role === self::ROLE_ATHLETE;
    }

    public function dashboardPath(): string
    {
        return match ($this->role) {
            self::ROLE_ADMIN => route('admin.dashboard'),
            self::ROLE_COACH => route('coach.dashboard'),
            default => route('player-dashboard'),
        };
    }

    /** The area a family trains in; members hear first about new requested sessions there. */
    public function preferredTown(): \Illuminate\Database\Eloquent\Relations\BelongsTo
    {
        return $this->belongsTo(Town::class, 'preferred_town_id');
    }

    /** A member with alerts on and an area chosen: emailed (and texted) about new requested sessions there. */
    public function getsRequestedSessionAlerts(): bool
    {
        return $this->isAthlete() && $this->hasActiveSubscription()
            && $this->request_alerts !== false && $this->preferred_town_id !== null;
    }

    public function coach(): HasOne
    {
        return $this->hasOne(Coach::class);
    }

    public function athleteBookings(): HasMany
    {
        return $this->hasMany(Booking::class, 'athlete_id');
    }

    public function sharedVideos(): HasMany
    {
        return $this->hasMany(SharedVideo::class, 'athlete_id');
    }
}
