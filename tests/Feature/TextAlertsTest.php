<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Coach;
use App\Models\Location;
use App\Models\TextMessage;
use App\Models\User;
use App\Services\SmsSender;
use App\Services\StripeService;
use App\Services\TextAlerts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee's text alerts: Family members who opt in get booking confirmations, a reminder 24 hours
 * before, and cancellations or changes by text. Everyone else keeps email only.
 */
class TextAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const MONDAY = '2026-11-30';

    private Location $park;

    private Coach $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Http::preventStrayRequests();
        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00:00', config('app.timezone')));
        config([
            'coachnow.sms.driver' => 'log', 'coachnow.sms.coaches' => false,
            'coachnow.subscription.gate_features' => true, 'coachnow.payments.sample_mode' => false,
            'coachnow.payments.convenience_fee' => 2, 'coachnow.payments.fee_waived_until' => null,
        ]);
        $this->app->instance(StripeService::class, new FakeStripe);

        $this->park = Location::query()->create(['name' => 'Sommers Bend', 'slug' => 'sommers-bend', 'area' => 'Temecula, CA', 'distance_miles' => 1, 'status' => 'live']);

        $user = new User;
        $user->forceFill(['name' => 'Casey Coach', 'email' => 'casey@example.test', 'password' => 'password', 'role' => 'coach', 'phone' => '(951) 555-0199', 'sms_opt_in' => true, 'email_verified_at' => now()])->save();
        $this->coach = new Coach;
        $this->coach->forceFill([
            'user_id' => $user->id, 'location_id' => $this->park->id, 'display_name' => 'Casey Coach', 'slug' => 'casey', 'status' => 'active', 'plan' => 'founding',
            'rate' => 40, 'group_rate' => 25, 'max_group_size' => 6, 'payment_instructions' => 'Venmo @casey-coach',
        ])->save();
        $this->coach->availabilitySlots()->create([
            'location_id' => $this->park->id, 'day_of_week' => 1, 'start_time' => '16:00', 'end_time' => '19:00', 'duration_minutes' => 60,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function family(string $name, bool $member = true, bool $optIn = true, string $phone = '(951) 555-0100'): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(5).'@example.test', 'password' => 'password', 'role' => 'athlete',
            'phone' => $phone, 'sms_opt_in' => $optIn, 'email_verified_at' => now(),
            'subscription_status' => $member ? 'active' : null, 'subscription_ends_at' => $member ? now()->addMonth() : null,
        ])->save();

        return $user;
    }

    private function book(User $parent, string $date = self::MONDAY, string $time = '16:00'): Booking
    {
        $this->actingAs($parent)->postJson('/api/bookings', [
            'coach' => 'casey', 'date' => $date, 'time' => $time, 'location_id' => $this->park->id, 'duration_minutes' => 60,
        ])->assertCreated();

        return Booking::query()->latest('id')->firstOrFail();
    }

    /** @return list<string> */
    private function textsTo(User $user): array
    {
        return TextMessage::query()->where('user_id', $user->id)->orderBy('id')->pluck('body')->all();
    }

    public function test_us_and_canadian_numbers_are_put_in_texting_form(): void
    {
        $this->assertSame('+19515550100', User::textableNumber('(951) 555-0100'));
        $this->assertSame('+19515550100', User::textableNumber('+1 951-555-0100'));
        $this->assertSame('+19515550100', User::textableNumber('1 951 555 0100'));
        $this->assertNull(User::textableNumber('+44 20 7946 0958'));
        $this->assertNull(User::textableNumber('(051) 555-0100'));
        $this->assertNull(User::textableNumber(''));
    }

    public function test_a_member_who_opted_in_gets_a_booking_confirmation_text(): void
    {
        $member = $this->family('Maria Member');
        $this->book($member);

        $texts = $this->textsTo($member);
        $this->assertCount(1, $texts);
        $this->assertStringContainsString('CoachNear: Booked! Maria Member with Casey Coach, Mon Nov 30 at 4:00 PM. Sommers Bend.', $texts[0]);
        $record = TextMessage::query()->where('user_id', $member->id)->sole();
        $this->assertSame('+19515550100', $record->to);
        $this->assertSame(TextMessage::LOGGED, $record->status, 'test mode only records the text');
        $this->assertLessThanOrEqual(160, strlen($texts[0]), 'fits in one text');
    }

    public function test_members_who_did_not_opt_in_and_non_members_only_get_email(): void
    {
        $notOptedIn = $this->family('Olive Off', optIn: false);
        $this->book($notOptedIn);

        // A non-member who ticked texts earlier (e.g. membership lapsed) gets nothing either.
        config(['coachnow.payments.fee_waived_until' => '2027-02-28']);
        $lapsed = $this->family('Nina Nonmember', member: false);
        $this->book($lapsed, self::MONDAY, '17:00');

        $this->assertSame(0, TextMessage::query()->count());
        Mail::assertSent(\App\Mail\BookingConfirmedMail::class, 2);
    }

    public function test_coaches_get_texts_only_when_switched_on(): void
    {
        $member = $this->family('Maria Member');
        $this->book($member);
        $this->assertSame([], $this->textsTo($this->coach->user), 'coach texts are off by default');

        config(['coachnow.sms.coaches' => true]);
        $this->book($member, '2026-12-07');
        $coachTexts = $this->textsTo($this->coach->user);
        $this->assertCount(1, $coachTexts);
        $this->assertStringContainsString('New booking - Maria Member (Maria Member), Mon Dec 7 at 4:00 PM', $coachTexts[0]);
    }

    public function test_cancellations_and_moves_are_texted_straight_away(): void
    {
        $member = $this->family('Maria Member');
        $first = $this->book($member);
        $second = $this->book($member, '2026-12-07');
        TextMessage::query()->delete();

        // Parent cancels.
        $this->actingAs($member)->postJson("/api/bookings/{$first->reference}/cancel")->assertOk();
        // Coach moves the other one and tells the parent.
        $this->actingAs($this->coach->user)->patchJson("/coach/schedule/sessions/{$second->id}/move", [
            'session_date' => '2026-12-08', 'session_time' => '17:00', 'notify_parent' => true, 'force_double_book' => true,
        ])->assertOk();
        // Then cancels it.
        $this->actingAs($this->coach->user)->deleteJson("/coach/schedule/sessions/{$second->id}")->assertOk();

        $texts = $this->textsTo($member);
        $this->assertCount(3, $texts, implode("\n", $texts));
        $this->assertStringContainsString("You cancelled Maria Member's session with Casey Coach on Mon Nov 30 at 4:00 PM.", $texts[0]);
        $this->assertStringContainsString("Casey Coach moved Maria Member's session from Mon Dec 7 at 4:00 PM to Tue Dec 8 at 5:00 PM.", $texts[1]);
        $this->assertStringContainsString("Casey Coach cancelled Maria Member's session on Tue Dec 8 at 5:00 PM.", $texts[2]);
    }

    public function test_a_reminder_goes_out_once_about_24_hours_before(): void
    {
        $member = $this->family('Maria Member');
        $booking = $this->book($member); // Booked 5 days ahead.
        $texts = app(TextAlerts::class);

        $this->assertSame(0, $texts->sendReminders(Carbon::parse('2026-11-29 15:00')), 'too early: 25 hours before');
        $this->assertSame(1, $texts->sendReminders(Carbon::parse('2026-11-29 16:15')));
        $this->assertSame(0, $texts->sendReminders(Carbon::parse('2026-11-29 16:30')), 'only once');

        $reminder = collect($this->textsTo($member))->last();
        $this->assertSame('CoachNear reminder: Maria Member has a session with Casey Coach tomorrow (Mon Nov 30) at 4:00 PM. Sommers Bend.', $reminder);
        $this->assertNotNull($booking->fresh()->reminder_texted_at);
    }

    public function test_no_reminder_for_a_session_booked_inside_the_last_day_or_cancelled(): void
    {
        $member = $this->family('Maria Member');
        Carbon::setTestNow(Carbon::parse('2026-11-30 08:00'));
        $lastMinute = $this->book($member); // 8 hours before: the confirmation is enough.

        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00'));
        $cancelled = $this->book($member, '2026-11-30', '17:00');
        $cancelled->update(['status' => 'cancelled']);

        $this->assertSame(0, app(TextAlerts::class)->sendReminders(Carbon::parse('2026-11-30 09:00')));
        $this->assertNotNull($lastMinute->fresh()->reminder_texted_at, 'handled, so it is not looked at again');
    }

    public function test_the_reminder_command_runs_on_the_schedule(): void
    {
        $this->family('Maria Member');
        $this->artisan('sms:reminders')->expectsOutputToContain('test mode')->assertExitCode(0);

        $events = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'sms:reminders'));
        $this->assertCount(1, $events);
        $this->assertSame('*/15 * * * *', $events->first()->expression);
    }

    public function test_members_turn_texts_on_from_their_dashboard(): void
    {
        $member = $this->family('Maria Member', optIn: false, phone: '');

        $page = $this->actingAs($member)->get('/player-dashboard')->assertOk();
        $page->assertSee('Add your mobile number for text alerts')->assertSee('Save text settings')->assertSee('Reply HELP for help, STOP to opt out', false);

        $this->post('/account/text-alerts', ['sms_opt_in' => '1', 'phone' => ''])->assertSessionHasErrors('phone', null, 'textAlerts');
        $this->post('/account/text-alerts', ['sms_opt_in' => '1', 'phone' => '+44 20 7946 0958'])->assertSessionHasErrors('phone', null, 'textAlerts');
        $this->assertFalse($member->fresh()->sms_opt_in);

        $this->post('/account/text-alerts', ['sms_opt_in' => '1', 'phone' => '951-555-0123'])->assertSessionHasNoErrors()->assertSessionHas('success');
        $member->refresh();
        $this->assertTrue($member->sms_opt_in);
        $this->assertNotNull($member->sms_opt_in_at);
        $this->assertSame('951-555-0123', $member->phone);
        $this->assertStringContainsString('Reply HELP for help, STOP to opt out.', $this->textsTo($member)[0]);

        $this->actingAs($member)->get('/player-dashboard')->assertSee('Texts are on')->assertDontSee('Add your mobile number for text alerts');

        $this->post('/account/text-alerts', ['phone' => '951-555-0123'])->assertSessionHas('success');
        $this->assertFalse($member->fresh()->sms_opt_in);
        $this->assertCount(1, $this->textsTo($member), 'no second confirmation text');
    }

    public function test_non_members_see_texts_as_a_membership_perk_and_cannot_turn_them_on(): void
    {
        $parent = $this->family('Nina Nonmember', member: false, optIn: false);

        $this->actingAs($parent)->get('/player-dashboard')->assertOk()
            ->assertSee('Texts for members')->assertSee('Text alerts for bookings, reminders &amp; changes', false)
            ->assertDontSee('Save text settings');

        $this->post('/account/text-alerts', ['sms_opt_in' => '1', 'phone' => '951-555-0123'])->assertSessionHasErrors('sms_opt_in', null, 'textAlerts');
        $this->assertFalse($parent->fresh()->sms_opt_in);
        $this->assertSame(0, TextMessage::query()->count());
    }

    public function test_twilio_sends_the_text_and_a_stop_reply_turns_texts_off(): void
    {
        config([
            'coachnow.sms.driver' => 'twilio',
            'services.twilio' => ['account_sid' => 'AC123', 'auth_token' => 'secret', 'api_key' => null, 'api_secret' => null, 'from' => '+18885550100', 'messaging_service_sid' => null],
        ]);
        $member = $this->family('Maria Member');
        Http::fake(['api.twilio.com/*' => Http::sequence()
            ->push(['sid' => 'SM111', 'status' => 'queued'], 201)
            ->push(['code' => 21610, 'message' => 'Attempt to send to unsubscribed recipient'], 400)]);

        $this->book($member);
        $this->book($member, '2026-12-07');

        Http::assertSent(fn (HttpRequest $r) => $r->url() === 'https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json'
            && $r['To'] === '+19515550100' && $r['From'] === '+18885550100' && str_starts_with($r['Body'], 'CoachNear: Booked!')
            && $r->hasHeader('Authorization', 'Basic '.base64_encode('AC123:secret')));
        $this->assertSame(['sent', 'failed'], TextMessage::query()->orderBy('id')->pluck('status')->all());
        $this->assertSame('SM111', TextMessage::query()->orderBy('id')->value('provider_sid'));
        $this->assertFalse($member->fresh()->sms_opt_in, 'they replied STOP, so texts show as off');
    }

    public function test_a_twilio_outage_never_stops_a_booking(): void
    {
        config([
            'coachnow.sms.driver' => 'twilio',
            'services.twilio' => ['account_sid' => 'AC123', 'auth_token' => 'secret', 'api_key' => null, 'api_secret' => null, 'from' => '+18885550100', 'messaging_service_sid' => null],
        ]);
        Http::fake(fn () => throw new \Illuminate\Http\Client\ConnectionException('timed out'));
        $member = $this->family('Maria Member');

        $this->book($member);

        $this->assertSame(1, Booking::query()->count());
        $this->assertSame('failed', TextMessage::query()->value('status'));
        Mail::assertSent(\App\Mail\BookingConfirmedMail::class);
    }

    public function test_texts_use_plain_characters(): void
    {
        $this->assertSame("Coach O'Neil - today... Jose", SmsSender::plain("Coach O\u{2019}Neil \u{2014} today\u{2026} Jos\u{00E9}"));
    }

    public function test_admin_sees_the_texts_and_whether_they_are_live(): void
    {
        $member = $this->family('Maria Member');
        $this->book($member);
        $admin = new User;
        $admin->forceFill(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'admin', 'email_verified_at' => now()])->save();

        $this->actingAs($admin)->get('/admin/texts')->assertOk()
            ->assertSee('Test mode')->assertSee('Maria Member')->assertSee('(951) ***-0100')
            ->assertSee('CoachNear: Booked!')->assertDontSee('555-0100');
    }
}
