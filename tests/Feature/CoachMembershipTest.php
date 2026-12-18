<?php

namespace Tests\Feature;

use App\Mail\CoachTrialEndingMail;
use App\Mail\SessionRequestForCoachMail;
use App\Mail\WelcomeUserMail;
use App\Models\Coach;
use App\Models\CoachGroupSession;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\Town;
use App\Models\User;
use App\Services\StripeService;
use App\Services\TrainingNearYouService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Stripe\Subscription;
use Tests\TestCase;

/**
 * Lee, Dec 15–17: coaches get 90 days of Full Access free, then choose Standard ($15/month:
 * profile, calendar, bookings, Open Group Sessions, reports) or Full Access ($25/month: adds
 * Request a Coach). Coaches with neither are hidden from families. The 10 Founding Coaches
 * he marks keep Full Access free for life.
 */
class CoachMembershipTest extends TestCase
{
    use RefreshDatabase;

    private Town $temecula;

    private Location $park;

    private FakeCoachStripe $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-18 09:00:00', config('app.timezone')));
        config([
            'coachnow.payments.sample_mode' => false,
            'coachnow.subscription.gate_features' => true,
            'coachnow.sms.driver' => 'log',
            'coachnow.sms.coaches' => false,
        ]);

        $this->stripe = new FakeCoachStripe;
        $this->app->instance(StripeService::class, $this->stripe);

        $this->temecula = Town::query()->firstOrCreate(['slug' => 'temecula'], ['name' => 'Temecula', 'sort_order' => 1]);
        $this->park = Location::query()->create(['name' => 'Crown Valley', 'slug' => 'crown-valley', 'area' => 'Temecula', 'distance_miles' => 1, 'status' => 'live']);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function coach(string $name = 'Coach Gabe', array $extra = []): Coach
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(4).'@example.test', 'password' => 'password',
            'role' => User::ROLE_COACH, 'phone' => '(951) 555-'.random_int(1000, 9999), 'email_verified_at' => now(),
        ])->save();

        $coach = new Coach;
        $coach->forceFill($extra + [
            'user_id' => $user->id, 'location_id' => $this->park->id, 'display_name' => $name, 'slug' => Str::slug($name),
            'status' => 'active', 'rate' => 60, 'group_rate' => 30, 'max_group_size' => 8,
            'sports' => ['Soccer'], 'sport' => 'Soccer', 'specialties' => [Coach::SPECIALTY_OPTIONS[0]],
            'specialty' => Coach::SPECIALTY_OPTIONS[0], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'ages' => 'Ages 8-14',
        ])->save();
        $coach->towns()->sync([$this->temecula->id]);

        return $coach->fresh(['user', 'towns', 'location']);
    }

    private function family(): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Pat Parent', 'email' => 'pat-'.Str::random(4).'@example.test', 'password' => 'password',
            'role' => User::ROLE_ATHLETE, 'phone' => '(951) 555-0100', 'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private function admin(): User
    {
        $admin = new User;
        $admin->forceFill(['name' => 'Admin', 'email' => 'admin-'.Str::random(4).'@example.test', 'password' => 'password', 'role' => User::ROLE_ADMIN])->save();

        return $admin;
    }

    private function onPlan(Coach $coach, string $plan, array $extra = []): Coach
    {
        $coach->forceFill($extra + [
            'stripe_subscription_id' => 'sub_'.$coach->id,
            'subscription_plan' => $plan,
            'subscription_status' => 'active',
            'subscription_ends_at' => now()->addMonth(),
            'subscription_cancel_at_period_end' => false,
        ])->save();

        return $coach->fresh(['user', 'towns', 'location']);
    }

    private function afterTheTrial(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-03-20 09:00:00', config('app.timezone')));
    }

    private function openRequest(User $family): SessionRequest
    {
        $reference = $this->actingAs($family)->postJson('/api/session-requests', [
            'town_id' => $this->temecula->id,
            'session_date' => now()->addDays(5)->toDateString(),
            'time_window' => 'Afternoon',
            'session_time' => '4:00 PM',
            'session_type' => 'Skills Training — Group Session',
            'sport' => 'Soccer',
            'min_players' => 2,
            'max_players' => 6,
        ])->assertCreated()->json('data.id');

        return SessionRequest::query()->where('reference', $reference)->sole();
    }

    private function accept(Coach $coach, SessionRequest $request)
    {
        return $this->actingAs($coach->user)->postJson("/api/session-requests/{$request->reference}/accept", [
            'price_per_player' => 25, 'location_id' => $this->park->id, 'session_time' => '17:00',
        ]);
    }

    // —— The 90-day trial ——

    public function test_a_new_coach_gets_90_days_of_full_access_free(): void
    {
        $gabe = $this->coach();

        $this->assertSame('2027-03-18 23:59:59', $gabe->trial_ends_at->format('Y-m-d H:i:s'));
        $this->assertTrue($gabe->isOnFreeTrial());
        $this->assertTrue($gabe->hasFullAccess());
        $this->assertTrue($gabe->isListed());
        $this->assertSame('trial', $gabe->membershipKey());
    }

    public function test_the_coach_welcome_email_gives_the_trial_end_date(): void
    {
        $this->post(route('become-a-coach.submit'), [
            'name' => 'Taylor Brooks', 'email' => 'taylor@example.test', 'phone' => '(951) 555-0166',
            'sports' => ['Soccer'], 'specialties' => [Coach::SPECIALTIES[0]], 'experience' => Coach::EXPERIENCE_OPTIONS[0],
            'bio' => 'Goalkeeper coach.', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ])->assertRedirect();

        $coach = Coach::query()->whereHas('user', fn ($q) => $q->where('email', 'taylor@example.test'))->sole();
        $this->assertSame('2027-03-18', $coach->trial_ends_at->toDateString());

        Mail::assertSent(WelcomeUserMail::class, fn (WelcomeUserMail $mail) => str_contains(strip_tags($mail->render()), 'You have Full Access free until March 18, 2027'));
    }

    public function test_after_the_trial_a_coach_without_a_plan_is_hidden_from_families(): void
    {
        $gabe = $this->coach();
        $group = CoachGroupSession::query()->create([
            'coach_id' => $gabe->id, 'location_id' => $this->park->id, 'session_type' => 'Skills Training — Group Session',
            'session_date' => '2027-03-25', 'session_time' => '17:00', 'duration_minutes' => 60, 'max_players' => 6,
            'price_per_player' => 25, 'status' => 'open', 'is_public' => true, 'sport' => 'Soccer',
        ]);
        $family = $this->family();

        $this->afterTheTrial();
        $gabe->refresh();

        $this->assertFalse($gabe->isListed());
        $this->assertSame('none', $gabe->membershipKey());
        $this->get('/find-a-coach')->assertOk()->assertDontSee('Coach Gabe');
        $this->get('/')->assertOk()->assertDontSee('Coach Gabe');
        $this->get('/coaches/coach-gabe')->assertNotFound();
        $this->actingAs($family)->get('/book/coach-gabe')->assertNotFound();
        $this->getJson('/api/coaches/coach-gabe/slots?date=2027-03-25')->assertNotFound();
        $this->assertSame([], app(TrainingNearYouService::class)->openGroupSessions(null));
        $this->assertNotNull($group->id);

        // The coach can still see their own profile and their dashboard says why.
        $this->actingAs($gabe->user)->get('/coaches/coach-gabe')->assertOk()->assertSee('your profile is hidden from families until you choose a plan');
        $this->actingAs($gabe->user)->get('/coach/dashboard')->assertOk()
            ->assertSee('Your profile is hidden from families')
            ->assertSee('Your free trial ended on Mar 18, 2027')
            ->assertSee('Choose Standard')
            ->assertSee('Choose Full Access');
    }

    public function test_paused_coaches_stay_hidden_whatever_their_plan(): void
    {
        $gabe = $this->onPlan($this->coach(), 'full');
        $gabe->forceFill(['status' => 'paused'])->save();

        $this->assertFalse($gabe->fresh()->isListed());
        $this->get('/find-a-coach')->assertDontSee('Coach Gabe');
    }

    // —— Standard vs Full Access ——

    public function test_standard_keeps_the_profile_live_but_not_request_a_coach(): void
    {
        $gabe = $this->coach();
        $this->afterTheTrial();
        $gabe = $this->onPlan($gabe, 'standard');
        $family = $this->family();

        $this->assertTrue($gabe->isListed());
        $this->assertFalse($gabe->hasFullAccess());
        $this->get('/find-a-coach')->assertSee('Coach Gabe');
        $this->get('/coaches/coach-gabe')->assertOk();
        $this->actingAs($family)->get('/request-a-coach')->assertOk()->assertDontSee('Coach Gabe');

        $request = $this->openRequest($family);
        Mail::assertNotSent(SessionRequestForCoachMail::class);
        $this->assertSame(0, SessionRequest::query()->visibleToCoach($gabe)->count());
        $this->assertSame([], app(TrainingNearYouService::class)->coachOpportunities($gabe));
        $this->accept($gabe, $request)->assertForbidden()->assertJsonFragment(['message' => 'Request a Coach is part of Full Access. Upgrade from your dashboard to accept family requests.']);

    }

    public function test_a_request_sent_straight_to_a_standard_coach_still_reaches_them(): void
    {
        $gabe = $this->coach();
        $this->afterTheTrial();
        $gabe = $this->onPlan($gabe, 'standard');
        $family = $this->family();

        // From the coach's own profile or Book Now page (team training, no open times).
        $this->actingAs($family)->get('/request-a-coach?coach=coach-gabe')->assertOk()->assertSee('Requesting <strong>Coach Gabe</strong>', false);

        $reference = $this->actingAs($family)->postJson('/api/session-requests', [
            'town_id' => $this->temecula->id, 'session_date' => now()->addDays(5)->toDateString(), 'time_window' => 'Afternoon',
            'session_time' => '4:00 PM', 'session_type' => 'Team Training — Group Session', 'sport' => 'Soccer',
            'min_players' => 2, 'max_players' => 6, 'requested_coach_ids' => [$gabe->id],
        ])->assertCreated()->json('data.id');
        $request = SessionRequest::query()->where('reference', $reference)->sole();

        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($gabe->user->email));
        $this->assertSame(1, SessionRequest::query()->visibleToCoach($gabe)->count());
        $this->accept($gabe, $request)->assertOk();
    }

    public function test_a_hidden_coach_gets_no_requests_at_all(): void
    {
        $gabe = $this->coach();
        $family = $this->family();
        $this->afterTheTrial();

        $this->actingAs($family)->get('/request-a-coach?coach=coach-gabe')->assertOk()->assertDontSee('Requesting <strong>Coach Gabe</strong>', false);
        $this->actingAs($family)->postJson('/api/session-requests', [
            'town_id' => $this->temecula->id, 'session_date' => now()->addDays(5)->toDateString(), 'time_window' => 'Afternoon',
            'session_time' => '4:00 PM', 'session_type' => 'Skills Training — Group Session', 'sport' => 'Soccer',
            'min_players' => 2, 'max_players' => 6, 'requested_coach_ids' => [$gabe->fresh()->id],
        ])->assertStatus(422);
        Mail::assertNotSent(SessionRequestForCoachMail::class);
    }

    public function test_full_access_gets_request_a_coach_alerts_and_can_accept(): void
    {
        $gabe = $this->coach();
        $this->afterTheTrial();
        $gabe = $this->onPlan($gabe, 'full');
        $family = $this->family();

        $request = $this->openRequest($family);

        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($gabe->user->email));
        $this->assertSame(1, SessionRequest::query()->visibleToCoach($gabe)->count());
        $this->accept($gabe, $request)->assertOk();
    }

    public function test_during_the_trial_every_coach_gets_request_a_coach(): void
    {
        $gabe = $this->coach();
        $request = $this->openRequest($this->family());

        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($gabe->user->email));
        $this->accept($gabe, $request)->assertOk();
    }

    // —— Founding coaches and free memberships ——

    public function test_founding_coaches_keep_full_access_free_for_life(): void
    {
        $gabe = $this->coach('Coach Gabe', ['founding_coach_at' => now()]);
        Carbon::setTestNow(Carbon::parse('2031-06-01 09:00:00', config('app.timezone')));
        $gabe->refresh();

        $this->assertTrue($gabe->isListed());
        $this->assertTrue($gabe->hasFullAccess());
        $this->assertSame('founding', $gabe->membershipKey());
        $this->get('/find-a-coach')->assertSee('Coach Gabe');
        $this->actingAs($gabe->user)->get('/coach/dashboard')->assertOk()
            ->assertSee('Founding Coach')
            ->assertSee('Full Access is free for life')
            ->assertDontSee('Choose Standard');

        $this->actingAs($gabe->user)->post('/coach/plan/checkout', ['plan' => 'full'])
            ->assertRedirect(route('coach.dashboard'))
            ->assertSessionHas('success', 'You’re a Founding Coach, so Full Access is free for life. Nothing to pay.');
        $this->assertSame([], $this->stripe->checkouts);
    }

    public function test_only_ten_coaches_can_be_founding_coaches(): void
    {
        $admin = $this->admin();
        $founders = collect(range(1, 10))->map(fn ($i) => $this->coach("Coach Founder {$i}", ['founding_coach_at' => now()]));
        $eleventh = $this->coach('Coach Eleven');

        $this->actingAs($admin)->from('/admin/coaches')->patch("/admin/coaches/{$eleventh->id}/founding", ['founding' => 1])
            ->assertRedirect('/admin/coaches')
            ->assertSessionHasErrors(['founding' => 'There are already 10 Founding Coaches. Remove the badge from one of them first.']);
        $this->assertFalse($eleventh->fresh()->isFoundingCoach());

        $this->actingAs($admin)->from('/admin/coaches')->patch("/admin/coaches/{$founders[0]->id}/founding", ['founding' => 0])->assertSessionHas('success');
        $this->actingAs($admin)->from('/admin/coaches')->patch("/admin/coaches/{$eleventh->id}/founding", ['founding' => 1])
            ->assertSessionHas('success', 'Coach Eleven is now a Founding Coach: Full Access, free for life.');
        $this->assertTrue($eleventh->fresh()->isFoundingCoach());
    }

    public function test_making_a_paying_coach_a_founding_coach_stops_their_billing(): void
    {
        $admin = $this->admin();
        $gabe = $this->onPlan($this->coach(), 'full');

        $this->actingAs($admin)->from('/admin/coaches')->patch("/admin/coaches/{$gabe->id}/founding", ['founding' => 1])
            ->assertSessionHas('success', 'Coach Gabe is now a Founding Coach: Full Access, free for life. Their paid plan was cancelled, so they won’t be charged again.');

        $this->assertSame([['sub_'.$gabe->id, true]], $this->stripe->cancels);
        $this->assertTrue($gabe->fresh()->subscription_cancel_at_period_end);
    }

    public function test_a_complimentary_membership_gives_a_coach_full_access(): void
    {
        $admin = $this->admin();
        $gabe = $this->coach();
        $this->afterTheTrial();

        $this->actingAs($admin)->from('/admin/coaches')->post("/admin/coaches/{$gabe->id}/complimentary", ['duration' => 'lifetime'])->assertSessionHas('success');

        $gabe = $gabe->fresh(['user']);
        $this->assertTrue($gabe->isListed());
        $this->assertTrue($gabe->hasFullAccess());
        $this->assertSame('complimentary', $gabe->membershipKey());
    }

    // —— Paying with Stripe ——

    public function test_choosing_a_plan_during_the_trial_charges_nothing_until_the_trial_ends(): void
    {
        $gabe = $this->coach();

        $this->actingAs($gabe->user)->post('/coach/plan/checkout', ['plan' => 'full'])
            ->assertRedirect('https://checkout.stripe.test/coach');

        $this->assertCount(1, $this->stripe->checkouts);
        [$coachId, $plan] = $this->stripe->checkouts[0];
        $this->assertSame([$gabe->id, 'full'], [$coachId, $plan]);
        $this->assertSame(
            '2027-03-18 23:59:59',
            Carbon::createFromTimestamp(StripeService::coachTrialEndFor($gabe), config('app.timezone'))->format('Y-m-d H:i:s')
        );
        $this->assertStringContainsString('No charge until your free trial ends on Mar 18, 2027. Then $25 every month', StripeService::coachCheckoutTerms($gabe, 'full'));
    }

    public function test_after_the_trial_checkout_charges_today(): void
    {
        $gabe = $this->coach();
        $this->afterTheTrial();
        $gabe->refresh();

        $this->assertNull(StripeService::coachTrialEndFor($gabe));
        $this->assertStringStartsWith('You’ll be charged $15 today, then $15 every month', StripeService::coachCheckoutTerms($gabe, 'standard'));

        $this->actingAs($gabe->user)->post('/coach/plan/checkout', ['plan' => 'gold'])->assertSessionHasErrors('plan');
    }

    public function test_stripe_tells_us_about_the_coach_plan_not_the_family_membership(): void
    {
        $gabe = $this->coach();
        $ends = Carbon::parse('2027-04-18 10:00:00', config('app.timezone'));

        $result = app(StripeService::class)->applySubscription(Subscription::constructFrom([
            'id' => 'sub_coach_1', 'customer' => 'cus_1', 'status' => 'active', 'cancel_at_period_end' => false,
            'current_period_end' => $ends->getTimestamp(),
            'metadata' => ['purpose' => 'coach_plan', 'coach_id' => (string) $gabe->id, 'user_id' => (string) $gabe->user_id, 'plan' => 'full'],
        ]));

        $this->assertNull($result, 'No family membership was touched.');
        $gabe = $gabe->fresh(['user']);
        $this->assertSame('sub_coach_1', $gabe->stripe_subscription_id);
        $this->assertSame('full', $gabe->subscription_plan);
        $this->assertSame('active', $gabe->subscription_status);
        $this->assertSame('2027-04-18 10:00:00', $gabe->subscription_ends_at->format('Y-m-d H:i:s'));
        $this->assertNull($gabe->user->subscription_status);
        $this->assertNull($gabe->user->stripe_subscription_id);
        $this->assertSame('full', $gabe->membershipKey());

        // Cancelled in Stripe: hidden after the trial.
        app(StripeService::class)->applySubscription(Subscription::constructFrom([
            'id' => 'sub_coach_1', 'customer' => 'cus_1', 'status' => 'canceled', 'cancel_at_period_end' => false,
            'current_period_end' => $ends->getTimestamp(),
            'metadata' => ['purpose' => 'coach_plan', 'coach_id' => (string) $gabe->id, 'plan' => 'full'],
        ]));
        $this->afterTheTrial();
        $this->assertFalse($gabe->fresh()->isListed());
    }

    public function test_the_webhook_routes_coach_plans_to_the_coach(): void
    {
        $gabe = $this->coach();
        config(['services.stripe.webhook_secret' => 'whsec_test']);
        $body = json_encode([
            'id' => 'evt_coach_1', 'object' => 'event', 'type' => 'customer.subscription.updated',
            'data' => ['object' => [
                'id' => 'sub_coach_2', 'object' => 'subscription', 'customer' => 'cus_2', 'status' => 'trialing', 'cancel_at_period_end' => false,
                'current_period_end' => Carbon::parse('2027-03-18 23:59:59', config('app.timezone'))->getTimestamp(),
                'metadata' => ['purpose' => 'coach_plan', 'coach_id' => (string) $gabe->id, 'plan' => 'standard'],
            ]],
        ]);
        $time = time();

        $this->call('POST', '/api/stripe/webhook', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_STRIPE_SIGNATURE' => "t={$time},v1=".hash_hmac('sha256', "{$time}.{$body}", 'whsec_test'),
        ], $body)->assertOk();

        $this->assertSame('standard', $gabe->fresh()->subscription_plan);
        $this->assertSame('trialing', $gabe->fresh()->subscription_status);
    }

    public function test_a_coach_can_switch_between_standard_and_full_access(): void
    {
        $gabe = $this->coach();
        $this->afterTheTrial();
        $gabe = $this->onPlan($gabe, 'standard');

        $this->actingAs($gabe->user)->get('/coach/dashboard')->assertSee('Standard')->assertSee('Upgrade to Full Access');

        $this->actingAs($gabe->user)->post('/coach/plan/change', ['plan' => 'full'])
            ->assertSessionHas('success', 'You’re on Full Access now. Request a Coach is on.');
        $this->assertSame([['sub_'.$gabe->id, 'full']], $this->stripe->changes);
        $this->assertTrue($gabe->fresh()->hasFullAccess());

        $this->actingAs($gabe->user)->post('/coach/plan/change', ['plan' => 'standard'])
            ->assertSessionHas('success', 'You’re on Standard now. Your profile stays live; Request a Coach is off.');
        $this->assertFalse($gabe->fresh()->hasFullAccess());
    }

    public function test_cancelling_keeps_the_plan_until_the_paid_period_ends(): void
    {
        $gabe = $this->coach();
        $this->afterTheTrial();
        $gabe = $this->onPlan($gabe, 'full', ['subscription_ends_at' => Carbon::parse('2027-04-20 09:00:00', config('app.timezone'))]);

        $this->actingAs($gabe->user)->post('/coach/plan', ['cancel' => 1])
            ->assertSessionHas('success', 'Plan cancelled. You stay on Find a Coach until Apr 20, 2027, and won’t be charged again.');
        $this->assertSame([['sub_'.$gabe->id, true]], $this->stripe->cancels);
        $this->assertTrue($gabe->fresh()->isListed());
        $this->actingAs($gabe->user)->get('/coach/dashboard')->assertSee('Keep my plan');

        $this->actingAs($gabe->user)->post('/coach/plan', ['cancel' => 0])->assertSessionHas('success', 'Your plan will keep renewing.');
        $this->assertFalse($gabe->fresh()->subscription_cancel_at_period_end);

        Carbon::setTestNow(Carbon::parse('2027-04-21 09:00:00', config('app.timezone')));
        $gabe->forceFill(['subscription_status' => 'canceled'])->save();
        $this->assertFalse($gabe->fresh()->isListed());
    }

    public function test_sample_mode_turns_the_plan_on_without_stripe(): void
    {
        config(['coachnow.payments.sample_mode' => true]);
        $this->stripe->on = false;
        $gabe = $this->coach();
        $this->afterTheTrial();

        $this->actingAs($gabe->user)->post('/coach/plan/checkout', ['plan' => 'standard'])
            ->assertRedirect(route('coach.dashboard'))
            ->assertSessionHas('success', 'Standard is on (sample mode, no charge).');
        $this->assertTrue($gabe->fresh()->isListed());
        $this->assertFalse($gabe->fresh()->hasFullAccess());
    }

    public function test_without_stripe_no_plan_is_given_away(): void
    {
        $this->stripe->on = false;
        $gabe = $this->coach();
        $this->afterTheTrial();

        $this->actingAs($gabe->user)->post('/coach/plan/checkout', ['plan' => 'full'])
            ->assertSessionHas('error', 'Plan checkout isn’t available right now. Please try again shortly.');
        $this->assertFalse($gabe->fresh()->isListed());
    }

    // —— Reminder before the trial ends ——

    public function test_coaches_are_reminded_a_week_before_their_trial_ends(): void
    {
        $gabe = $this->coach();
        $founder = $this->coach('Coach Daisy', ['founding_coach_at' => now()]);
        $payer = $this->onPlan($this->coach('Coach Lee'), 'full', ['subscription_ends_at' => Carbon::parse('2027-04-18 09:00:00', config('app.timezone'))]);
        $later = $this->coach('Coach Later');
        $later->forceFill(['trial_ends_at' => Carbon::parse('2027-05-01 23:59:59', config('app.timezone'))])->save();

        Carbon::setTestNow(Carbon::parse('2027-03-12 09:00:00', config('app.timezone')));
        $this->artisan('coaches:trial-reminders')->assertSuccessful();
        $this->artisan('coaches:trial-reminders')->assertSuccessful();

        Mail::assertSent(CoachTrialEndingMail::class, 1);
        Mail::assertSent(CoachTrialEndingMail::class, function (CoachTrialEndingMail $mail) use ($gabe) {
            $html = $mail->render();

            return $mail->hasTo($gabe->user->email)
                && str_contains(strip_tags($html), 'Your free trial ends on March 18, 2027')
                && str_contains($html, 'Standard')
                && str_contains($html, 'Full Access');
        });
        $this->assertNotNull($gabe->fresh()->trial_reminder_sent_at);
    }

    // —— Admin ——

    public function test_the_admin_coach_list_shows_each_coachs_membership(): void
    {
        $admin = $this->admin();
        $this->coach('Coach Trial');
        $this->coach('Coach Founder', ['founding_coach_at' => now()]);
        $this->onPlan($this->coach('Coach Payer'), 'standard', ['subscription_ends_at' => Carbon::parse('2027-01-18 09:00:00', config('app.timezone'))]);

        $this->actingAs($admin)->get('/admin/coaches')->assertOk()
            ->assertSee('Free trial until Mar 18, 2027')
            ->assertSee('Founding Coach (free for life)')
            ->assertSee('Standard, renews Jan 18, 2027')
            ->assertSee('1 of 10 Founding Coaches')
            ->assertDontSee('Subscription plan')
            ->assertDontSee('Premium');

        $this->actingAs($admin)->get('/admin/coaches?plan=founding')->assertSee('Coach Founder')->assertDontSee('Coach Trial');
        $this->actingAs($admin)->get('/admin/coaches?plan=hidden')->assertDontSee('Coach Founder');
    }
}

/**
 * Coach plan checkouts, plan changes and cancellations without the network.
 */
class FakeCoachStripe extends FakeStripe
{
    /** @var list<array{0: int, 1: string}> */
    public array $checkouts = [];

    /** @var list<array{0: string, 1: string}> */
    public array $changes = [];

    /** @var list<array{0: string, 1: bool}> */
    public array $cancels = [];

    public function createCoachPlanCheckout(Coach $coach, string $plan, string $successUrl, string $cancelUrl): \Stripe\Checkout\Session
    {
        $this->checkouts[] = [$coach->id, $plan];

        return \Stripe\Checkout\Session::constructFrom(['id' => 'cs_coach', 'url' => 'https://checkout.stripe.test/coach']);
    }

    public function changeCoachPlan(Coach $coach, string $plan): void
    {
        $this->changes[] = [(string) $coach->stripe_subscription_id, $plan];
        $coach->forceFill(['subscription_plan' => $plan])->save();
    }

    public function setCoachPlanCancelAtPeriodEnd(Coach $coach, bool $cancel): void
    {
        $this->cancels[] = [(string) $coach->stripe_subscription_id, $cancel];
        $coach->forceFill(['subscription_cancel_at_period_end' => $cancel])->save();
    }
}
