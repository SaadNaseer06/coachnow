<?php

return [
    'ffmpeg_path' => env('FFMPEG_PATH'),
    'max_video_upload_kb' => (int) env('MAX_VIDEO_UPLOAD_KB', 102400), // 100 MB
    'admin_email' => env('MAIL_ADMIN_ADDRESS', env('MAIL_FROM_ADDRESS', 'support@coachnow.com')),
    // Emailed about every new player and coach sign-up (comma-separated). Defaults to the
    // contact email (Lee's). Set it to "off" to stop the emails.
    'signup_alert_emails' => env('COACHNOW_SIGNUP_ALERT_EMAILS', env('COACHNOW_CONTACT_EMAIL')),
    'mail_logo_url' => env('MAIL_LOGO_URL'),
    // CoachNear rebrand: the main address, and old addresses whose page visits redirect to it.
    'domain' => [
        'canonical_host' => env('COACHNOW_CANONICAL_HOST'),
        'redirect_hosts' => array_values(array_filter(array_map(
            fn ($host) => strtolower(trim($host)),
            explode(',', (string) env('COACHNOW_REDIRECT_HOSTS', ''))
        ))),
    ],
    // Shown in the footer and on the Contact page. Leave the phone empty to hide it.
    'contact' => [
        'email' => env('COACHNOW_CONTACT_EMAIL', env('MAIL_ADMIN_ADDRESS', env('MAIL_FROM_ADDRESS'))),
        'phone' => env('COACHNOW_CONTACT_PHONE'),
    ],
    'ollama' => [
        'base_url' => env('OLLAMA_BASE_URL', 'http://127.0.0.1:11434'),
        'model' => env('OLLAMA_MODEL', 'llama3.2:3b'),
        'timeout' => (int) env('OLLAMA_TIMEOUT', 120),
        // If no AI provider is available, still return a professional draft.
        'fallback_enabled' => filter_var(env('OLLAMA_FALLBACK', true), FILTER_VALIDATE_BOOL),
    ],
    // Free cloud AI for live/shared hosting (Ollama cannot run on most shared hosts).
    // Get a key at https://console.groq.com/keys
    'groq' => [
        'api_key' => env('GROQ_API_KEY'),
        'base_url' => rtrim(env('GROQ_BASE_URL', 'https://api.groq.com/openai/v1'), '/'),
        // Must be a model your Groq account can access (llama-3.3 may be unavailable).
        'model' => env('GROQ_MODEL', 'openai/gpt-oss-20b'),
        'timeout' => (int) env('GROQ_TIMEOUT', 90),
    ],

    'marketplace' => [
        // Launch day (YYYY-MM-DD). Unset = pre-launch: every coach has marketplace access.
        'launch_date' => env('COACHNOW_LAUNCH_DATE'),
        // All coaches get open-request access for this many months after launch.
        'free_months' => (int) env('COACHNOW_FREE_MARKETPLACE_MONTHS', 3),
    ],

    'coaches' => [
        // Off (Lee, Dec 2026): a new coach goes live on Find a Coach as soon as their profile has
        // everything an admin would need to publish it. Admins can still pause or hide anyone.
        // Set COACHNOW_COACH_APPROVAL=true to hold new coaches for manual approval again.
        'require_approval' => (bool) env('COACHNOW_COACH_APPROVAL', false),
    ],

    'sms' => [
        // log = test mode: texts are only recorded (admin > Texts), nothing is sent.
        // twilio = real texts, once the Twilio keys and number are in .env.
        'driver' => env('SMS_DRIVER', 'log'),
        // Parents with an active Family membership who opt in get texts. Coaches only when this is on.
        'coaches' => filter_var(env('COACHNOW_SMS_COACHES', false), FILTER_VALIDATE_BOOL),
        // Reminder texts go out this many hours before a session.
        'reminder_hours' => (int) env('COACHNOW_SMS_REMINDER_HOURS', 24),
    ],

    'booking' => [
        // How far ahead parents can book on Book Now (month calendar).
        'horizon_days' => (int) env('COACHNOW_BOOKING_HORIZON_DAYS', 180),
        // Most sessions in one checkout (multi-date / recurring).
        'max_sessions_per_checkout' => (int) env('COACHNOW_MAX_SESSIONS_PER_CHECKOUT', 24),
    ],

    'subscription' => [
        // Parent "Family membership": books Open Group Sessions, coach reports + skill progress, text alerts.
        'price' => (float) env('COACHNOW_PARENT_SUBSCRIPTION_PRICE', 10),
        'name' => env('COACHNOW_PARENT_SUBSCRIPTION_NAME', 'CoachNear Family Membership'),
        // New families get the full membership free for this many days after signing up (0 = no trial).
        'trial_days' => (int) env('COACHNOW_FAMILY_TRIAL_DAYS', 90),
        // false = everyone can use member features (handy while testing); the fee waiver still needs a membership.
        'gate_features' => filter_var(env('COACHNOW_GATE_MEMBER_FEATURES', true), FILTER_VALIDATE_BOOL),
    ],

    'coach_plans' => [
        // New coaches get Full Access free for this many days after signing up.
        'trial_days' => (int) env('COACHNOW_COACH_TRIAL_DAYS', 90),
        // Founding Coaches (marked in admin) keep Full Access free for life. Lee: the first 10.
        'founding_limit' => (int) env('COACHNOW_FOUNDING_COACH_LIMIT', 10),
        // Coaches are emailed this many days before their free trial ends.
        'reminder_days' => (int) env('COACHNOW_COACH_TRIAL_REMINDER_DAYS', 7),
        'standard' => [
            'name' => 'Standard',
            'price' => (float) env('COACHNOW_COACH_STANDARD_PRICE', 15),
            'stripe_product' => env('COACHNOW_COACH_STANDARD_PRODUCT', 'coachnear_coach_standard'),
            'summary' => 'Your Find a Coach profile, calendar, bookings, Open Group Sessions and player reports.',
        ],
        'full' => [
            'name' => 'Full Access',
            'price' => (float) env('COACHNOW_COACH_FULL_PRICE', 25),
            'stripe_product' => env('COACHNOW_COACH_FULL_PRODUCT', 'coachnear_coach_full'),
            'summary' => 'Everything in Standard, plus Request a Coach: see families’ requests near you, get alerts and accept them.',
        ],
    ],

    'payments' => [
        // When true: no Stripe. Bookings and memberships are samples (testing only).
        'sample_mode' => filter_var(env('COACHNOW_SAMPLE_PAYMENTS', false), FILTER_VALIDATE_BOOL),
        // Families pay the coach directly. The per-session CoachNear booking fee was removed in
        // December 2026 at Lee's request (0 = no fee anywhere). The code stays only so fees
        // already paid can still be refunded.
        'convenience_fee' => (float) env('COACHNOW_CONVENIENCE_FEE', 0),
        // Old launch offer for that fee. Empty = no offer.
        'fee_waived_until' => env('COACHNOW_FEE_WAIVED_UNTIL'),
        // Parents may cancel direct/group bookings up to this many hours before start. The coach
        // handles any session money; the CoachNear fee is non-refundable when the parent cancels.
        'cancel_cutoff_hours' => (int) env('COACHNOW_CANCEL_CUTOFF_HOURS', 24),
        // Give the CoachNear fee back when the coach is the one who cancels.
        'refund_fee_on_coach_cancel' => filter_var(env('COACHNOW_REFUND_FEE_ON_COACH_CANCEL', true), FILTER_VALIDATE_BOOL),
    ],
];
