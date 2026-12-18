<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('mail:test {email?}', function (?string $email = null) {
    $to = $email ?: (string) config('coachnow.admin_email');
    $mailer = (string) config('mail.default');

    if ($to === '') {
        $this->error('No recipient. Pass an email or set MAIL_ADMIN_ADDRESS.');

        return 1;
    }

    if ($mailer === 'resend' && blank(config('services.resend.key'))) {
        $this->error('RESEND_API_KEY is empty. Create a key at https://resend.com/api-keys');

        return 1;
    }

    try {
        $user = App\Models\User::query()->first() ?: new App\Models\User([
            'name' => 'CoachNear Tester',
            'email' => $to,
            'role' => 'athlete',
        ]);

        Illuminate\Support\Facades\Mail::to($to)->send(new App\Mail\WelcomeUserMail($user));
    } catch (Throwable $e) {
        $this->error('Mail send failed: '.$e->getMessage());

        if (str_contains($e->getMessage(), 'did not match expected CN')) {
            $this->warn('Host is blocking remote SMTP. Use MAIL_MAILER=resend + RESEND_API_KEY instead.');
        }

        return 1;
    }

    $via = $mailer === 'smtp'
        ? 'smtp ('.config('mail.mailers.smtp.host').')'
        : $mailer;

    $this->info("Branded test email sent to {$to} via {$via}.");

    return 0;
})->purpose('Send a branded CoachNear test email (SMTP or Resend)');

Artisan::command('mail:diagnose', function () {
    $mailer = (string) config('mail.default');
    $this->info('Mailer: '.$mailer);
    $this->info('From: '.config('mail.from.address'));
    $this->info('Admin: '.config('coachnow.admin_email'));

    if ($mailer === 'resend') {
        $key = (string) config('services.resend.key');
        $this->info('RESEND_API_KEY: '.($key !== '' ? 'set ('.strlen($key).' chars)' : '(empty)'));
        $this->comment('Resend uses HTTPS — no SMTP ports. Verify domain at https://resend.com/domains or use onboarding@resend.dev for tests.');

        return 0;
    }

    $host = (string) config('mail.mailers.smtp.host');
    $port = (int) config('mail.mailers.smtp.port', 587);
    $scheme = config('mail.mailers.smtp.scheme');

    $this->info("Configured SMTP: {$host}:{$port} scheme=".($scheme ?: 'null'));
    $this->info('Username: '.(config('mail.mailers.smtp.username') ?: '(empty)'));
    $this->warn('If SMTP is blocked on live, switch to MAIL_MAILER=resend + RESEND_API_KEY.');

    $targets = [
        ['smtp.gmail.com', 587],
        ['smtp.gmail.com', 465],
        [$host, $port],
    ];

    foreach ($targets as [$checkHost, $checkPort]) {
        if ($checkHost === '') {
            continue;
        }

        $this->line('');
        $this->comment("Probing {$checkHost}:{$checkPort} …");

        $errno = 0;
        $errstr = '';
        $remote = ($checkPort === 465 ? 'ssl://' : '').$checkHost;
        $socket = @stream_socket_client(
            $remote.':'.$checkPort,
            $errno,
            $errstr,
            12,
            STREAM_CLIENT_CONNECT,
            stream_context_create([
                'ssl' => [
                    'capture_peer_cert' => true,
                    'verify_peer' => false,
                    'verify_peer_name' => false,
                ],
            ])
        );

        if (! $socket) {
            $this->error("Connect failed: {$errstr} ({$errno})");
            continue;
        }

        $params = stream_context_get_params($socket);
        $cert = $params['options']['ssl']['peer_certificate'] ?? null;
        $cn = null;

        if ($cert) {
            $parsed = openssl_x509_parse($cert);
            $cn = $parsed['subject']['CN'] ?? null;
        }

        if ($checkPort === 587) {
            fread($socket, 1024);
            fwrite($socket, "EHLO coachnow\r\n");
            fread($socket, 1024);
            fwrite($socket, "STARTTLS\r\n");
            fread($socket, 1024);
            $crypto = @stream_socket_enable_crypto($socket, true, STREAM_CRYPTO_METHOD_TLS_CLIENT);
            $params = stream_context_get_params($socket);
            $cert = $params['options']['ssl']['peer_certificate'] ?? null;
            if ($cert) {
                $parsed = openssl_x509_parse($cert);
                $cn = $parsed['subject']['CN'] ?? $cn;
            }
            $this->line('STARTTLS: '.($crypto ? 'ok' : 'failed'));
        }

        fclose($socket);

        if ($cn) {
            $this->line("Certificate CN: {$cn}");
            if ($checkHost === 'smtp.gmail.com' && $cn !== 'smtp.gmail.com' && ! str_contains((string) $cn, 'google')) {
                $this->error('Host is rewriting Gmail SMTP to its own server. Remote Gmail SMTP is blocked.');
                $this->warn('Use MAIL_MAILER=resend + RESEND_API_KEY (HTTPS API — no SMTP).');
            } else {
                $this->info('Certificate looks OK for this target.');
            }
        } else {
            $this->line('No certificate captured.');
        }
    }

    return 0;
})->purpose('Diagnose mail config (Resend or SMTP interception)');

Artisan::command('sms:reminders', function (App\Services\TextAlerts $texts) {
    $count = $texts->sendReminders();
    $this->info("Reminder texts: {$count}".(config('coachnow.sms.driver') === 'twilio' ? ' sent.' : ' recorded (test mode, nothing sent).'));

    return 0;
})->purpose('Text opted-in members (and coaches, if on) about sessions in the next 24 hours');

Artisan::command('sms:test {phone}', function (string $phone) {
    $to = App\Models\User::textableNumber($phone);
    if (! $to) {
        $this->error('Enter a full US or Canadian mobile number, e.g. 9515550123.');

        return 1;
    }

    $driver = (string) config('coachnow.sms.driver');
    $this->info('SMS driver: '.$driver.($driver === 'twilio' ? '' : ' (test mode: nothing is sent)'));
    if ($driver === 'twilio' && ! App\Services\SmsSender::isConfigured()) {
        $this->error('Twilio is not set up: TWILIO_ACCOUNT_SID, TWILIO_AUTH_TOKEN (or TWILIO_API_KEY + TWILIO_API_SECRET) and TWILIO_FROM (or TWILIO_MESSAGING_SERVICE_SID) are needed.');

        return 1;
    }

    $record = app(App\Services\SmsSender::class)->send(null, $to, 'CoachNear: This is a test text. Booking alerts are working.', 'test');
    $this->line("Result: {$record->status} to {$record->maskedTo()}".($record->error ? " - {$record->error}" : ''));

    return $record->status === App\Models\TextMessage::FAILED ? 1 : 0;
})->purpose('Send one test text to check the Twilio setup');

Artisan::command('coaches:trial-reminders', function (App\Services\AppMailer $mailer) {
    $until = now()->addDays(max(1, (int) config('coachnow.coach_plans.reminder_days', 7)))->endOfDay();

    $coaches = App\Models\Coach::query()
        ->with('user')
        ->where('status', '!=', 'paused')
        ->whereNull('founding_coach_at')
        ->whereNull('trial_reminder_sent_at')
        ->where('trial_ends_at', '>', now())
        ->where('trial_ends_at', '<=', $until)
        ->get()
        ->filter(fn (App\Models\Coach $coach) => filled($coach->user?->email) && ! $coach->hasFreeFullAccess() && ! $coach->hasPaidPlan());

    $sent = 0;
    foreach ($coaches as $coach) {
        // Claim first so two overlapping runs can't email the same coach twice.
        $claimed = App\Models\Coach::query()->whereKey($coach->id)->whereNull('trial_reminder_sent_at')->update(['trial_reminder_sent_at' => now()]);
        if ($claimed) {
            $mailer->sendCoachTrialEnding($coach);
            $sent++;
        }
    }

    $this->info("Trial reminders sent: {$sent}");

    return 0;
})->purpose('Email coaches a week before their free trial ends');

Illuminate\Support\Facades\Schedule::command('sms:reminders')->everyFifteenMinutes()->withoutOverlapping();
Illuminate\Support\Facades\Schedule::command('coaches:trial-reminders')->dailyAt('09:00')->withoutOverlapping();
