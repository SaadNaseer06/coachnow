<?php

namespace Tests\Feature;

use App\Mail\NewSignupMail;
use App\Mail\WelcomeUserMail;
use App\Models\Coach;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee, Dec 15: families get the full Family membership free for 90 days from sign-up, then
 * fall back to the free account. The owner gets an email for every new player and coach.
 */
class FamilyTrialAndSignupAlertsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-15 10:00:00', config('app.timezone')));
        config([
            'coachnow.subscription.gate_features' => true,
            'coachnow.subscription.price' => 10,
            'coachnow.subscription.trial_days' => 90,
            'coachnow.payments.sample_mode' => false,
            'coachnow.sms.coaches' => false,
            'coachnow.signup_alert_emails' => 'owner@example.test',
        ]);
        $this->app->instance(StripeService::class, new FakeStripe);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function athlete(array $extra = []): User
    {
        $user = new User;
        $user->forceFill($extra + [
            'name' => 'Trial Family', 'email' => 'family-'.Str::random(6).'@example.test', 'password' => 'password',
            'role' => User::ROLE_ATHLETE, 'phone' => '(951) 555-0101', 'sport' => 'Soccer', 'email_verified_at' => now(),
        ])->save();

        return $user->fresh();
    }

    private function registerFamily(): User
    {
        $this->post(route('register.store'), [
            'name' => 'Jamie Rivera', 'email' => 'jamie@example.test', 'phone' => '(951) 555-0123',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
            'role' => 'athlete', 'sport' => 'Soccer',
        ])->assertRedirect();

        return User::query()->where('email', 'jamie@example.test')->firstOrFail();
    }

    public function test_a_new_family_gets_every_member_feature_free_for_90_days(): void
    {
        $family = $this->registerFamily();

        $this->assertSame('2027-03-15 23:59:59', $family->trial_ends_at->format('Y-m-d H:i:s'));
        $this->assertTrue($family->isOnlyOnFreeTrial());
        $this->assertTrue($family->hasActiveSubscription());
        $this->assertTrue($family->hasMemberAccess());
        $this->assertTrue($family->canGetTextAlerts());
        $this->assertFalse($family->hasPaidMembership());
        $this->assertNull($family->stripe_subscription_id);

        Mail::assertSent(WelcomeUserMail::class, fn (WelcomeUserMail $mail) => str_contains($mail->render(), 'until **March 15, 2027**')
            || str_contains($mail->render(), 'March 15, 2027'));

        // Day 91: back to the free account.
        Carbon::setTestNow(Carbon::parse('2027-03-16 08:00:00', config('app.timezone')));
        $family->refresh();
        $this->assertFalse($family->isOnFreeTrial());
        $this->assertFalse($family->hasActiveSubscription());
        $this->assertFalse($family->hasMemberAccess());
        $this->assertFalse($family->canGetTextAlerts());
    }

    public function test_the_dashboard_shows_the_trial_and_nothing_can_be_charged_during_it(): void
    {
        $family = $this->athlete(['trial_ends_at' => Carbon::parse('2027-03-15 23:59:59', config('app.timezone'))]);

        $this->actingAs($family)->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('Free trial · Family Member')
            ->assertSee('Free until Mar 15, 2027')
            ->assertSee('data-membership-trial', false)
            ->assertDontSee('Cancel membership')
            ->assertDontSee('See membership');

        $this->actingAs($family)->post(route('subscription.checkout'))
            ->assertRedirect(route('player-dashboard'))
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'free trial') && str_contains($message, 'Mar 15, 2027'));
        $this->assertNull($family->fresh()->stripe_subscription_id);
        $this->assertNull($family->fresh()->subscription_status);

        $this->actingAs($family)->from(route('player-dashboard'))->post(route('subscription.update'), ['cancel' => 1])
            ->assertSessionHas('success', 'You’re on the free trial, so there’s nothing to cancel or pay.');
    }

    public function test_after_the_trial_the_family_sees_the_10_dollar_membership_again(): void
    {
        $family = $this->athlete(['trial_ends_at' => now()->subDay()]);

        $this->actingAs($family)->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('Family Membership · $10/mo')
            ->assertSee('Become a member')
            ->assertDontSee('data-membership-trial', false);
    }

    public function test_a_paying_member_on_a_trial_still_sees_their_paid_membership(): void
    {
        $family = $this->athlete([
            'trial_ends_at' => now()->addDays(90),
            'stripe_subscription_id' => 'sub_test_123',
            'subscription_status' => 'active',
            'subscription_ends_at' => now()->addMonth(),
        ]);

        $this->assertFalse($family->isOnlyOnFreeTrial());
        $this->actingAs($family)->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('Cancel membership')
            ->assertDontSee('data-membership-trial', false);
    }

    public function test_stripe_renewal_dates_are_saved_in_the_sites_own_time(): void
    {
        $family = $this->athlete(['stripe_subscription_id' => 'sub_paused_123', 'membership_email_sent_for' => 'sub_paused_123']);
        $ends = Carbon::parse('2027-03-14 23:59:59', config('app.timezone'));

        app(StripeService::class)->applySubscription(\Stripe\Subscription::constructFrom([
            'id' => 'sub_paused_123', 'customer' => 'cus_123', 'status' => 'trialing', 'cancel_at_period_end' => false,
            'current_period_end' => $ends->getTimestamp(), 'metadata' => ['user_id' => (string) $family->id],
        ]));

        $family->refresh();
        $this->assertSame('2027-03-14 23:59:59', $family->subscription_ends_at->format('Y-m-d H:i:s'));
        $this->assertTrue($family->hasPaidMembership());
        $this->actingAs($family)->get(route('player-dashboard'))->assertSee('Next billing date: Mar 14, 2027');
    }

    public function test_coaches_get_no_family_trial(): void
    {
        $this->post(route('register.store'), [
            'name' => 'Morgan Diaz', 'email' => 'morgan@example.test', 'phone' => '(951) 555-0144',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
            'role' => 'coach', 'sport' => 'Soccer', 'specialty' => Coach::SPECIALTIES[0],
            'experience' => Coach::EXPERIENCE_OPTIONS[0], 'bio' => 'Youth soccer coach.',
        ])->assertRedirect();

        $coach = User::query()->where('email', 'morgan@example.test')->firstOrFail();
        $this->assertNull($coach->trial_ends_at);
        $this->assertFalse($coach->isOnFreeTrial());
    }

    public function test_the_owner_is_emailed_about_every_new_player_and_coach(): void
    {
        $this->registerFamily();

        Mail::assertSent(NewSignupMail::class, function (NewSignupMail $mail) {
            $html = $mail->render();

            return $mail->hasTo('owner@example.test')
                && $mail->envelope()->subject === 'New player signed up: Jamie Rivera'
                && str_contains($html, 'jamie@example.test')
                && str_contains($html, 'Mar 15, 2027');
        });

        $this->post(route('logout'));

        $this->post(route('become-a-coach.submit'), [
            'name' => 'Taylor Brooks', 'email' => 'taylor@example.test', 'phone' => '(951) 555-0166',
            'sports' => ['Soccer'], 'specialties' => [Coach::SPECIALTIES[0]], 'experience' => Coach::EXPERIENCE_OPTIONS[0],
            'bio' => 'Goalkeeper coach.', 'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
        ])->assertRedirect();

        Mail::assertSent(NewSignupMail::class, fn (NewSignupMail $mail) => $mail->hasTo('owner@example.test')
            && $mail->envelope()->subject === 'New coach signed up: Taylor Brooks'
            && ! str_contains($mail->render(), 'Free trial'));
        Mail::assertSent(NewSignupMail::class, 2);
    }

    public function test_the_owner_gets_one_email_per_new_coach_not_two(): void
    {
        config(['coachnow.admin_email' => 'admin-inbox@example.test', 'coachnow.coaches.require_approval' => false]);

        $this->post(route('register.store'), [
            'name' => 'Catalin Test', 'email' => 'catalin@example.test', 'phone' => '(951) 555-0188',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
            'role' => 'coach', 'sport' => 'Soccer', 'specialty' => Coach::SPECIALTIES[0],
            'experience' => Coach::EXPERIENCE_OPTIONS[0], 'bio' => 'Coach.',
        ])->assertRedirect();

        Mail::assertSent(NewSignupMail::class, 1);
        Mail::assertNotSent(\App\Mail\CoachPendingReviewMail::class);

        // With approval back on, the admin is still asked to review.
        config(['coachnow.coaches.require_approval' => true]);
        $this->post(route('logout'));
        $this->post(route('register.store'), [
            'name' => 'Waiting Coach', 'email' => 'waiting@example.test', 'phone' => '(951) 555-0189',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1',
            'role' => 'coach', 'sport' => 'Soccer', 'specialty' => Coach::SPECIALTIES[0],
            'experience' => Coach::EXPERIENCE_OPTIONS[0], 'bio' => 'Coach.',
        ])->assertRedirect();
        Mail::assertSent(\App\Mail\CoachPendingReviewMail::class, fn ($mail) => $mail->hasTo('admin-inbox@example.test') && ! $mail->live);
    }

    public function test_signup_emails_can_be_switched_off(): void
    {
        config(['coachnow.signup_alert_emails' => 'off']);

        $this->registerFamily();

        Mail::assertNotSent(NewSignupMail::class);
    }

    public function test_the_admin_list_shows_who_is_on_the_free_trial(): void
    {
        $admin = new User;
        $admin->forceFill(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => User::ROLE_ADMIN])->save();
        $this->athlete(['name' => 'Trial Kid', 'trial_ends_at' => Carbon::parse('2027-03-15 23:59:59', config('app.timezone'))]);
        $this->athlete(['name' => 'Expired Kid', 'trial_ends_at' => now()->subDay()]);

        $this->actingAs($admin)->get(route('admin.athletes'))
            ->assertOk()
            ->assertSee('Free trial · until Mar 15')
            ->assertSee('Not a member');
    }
}
