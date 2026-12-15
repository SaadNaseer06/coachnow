<?php

namespace Tests\Feature;

use App\Mail\CoachPendingReviewMail;
use App\Mail\CoachStatusChangedMail;
use App\Models\Coach;
use App\Models\Location;
use App\Models\Town;
use App\Models\User;
use App\Services\NominatimGeocoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee, Dec 2026: no manual approval step. A coach goes live on Find a Coach as soon as their
 * profile is complete; admins can still pause anyone, and approval can be switched back on.
 */
class CoachGoesLiveTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        config(['coachnow.admin_email' => 'admin-inbox@example.test', 'coachnow.coaches.require_approval' => false]);
        $this->mock(NominatimGeocoder::class, fn ($mock) => $mock->shouldReceive('geocode')->andReturn(['lat' => 33.7, 'lng' => -117.3, 'label' => 'test']));
        Location::query()->create([
            'name' => 'Sommers Bend', 'slug' => 'sommers-bend', 'area' => 'Temecula, CA', 'distance_miles' => 1, 'status' => 'live',
            'latitude' => 33.4936, 'longitude' => -117.1484,
        ]);
    }

    private function coach(string $name, string $status = 'pending'): Coach
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(5).'@example.test', 'password' => 'password',
            'role' => User::ROLE_COACH, 'phone' => '(951) 555-0199', 'email_verified_at' => now(),
        ])->save();

        $coach = new Coach;
        $coach->forceFill([
            'user_id' => $user->id, 'display_name' => $name, 'slug' => Str::slug($name), 'status' => $status, 'plan' => 'trial',
            'sport' => 'Soccer', 'specialty' => Coach::SPECIALTIES[0], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'bio' => 'I coach.',
        ])->save();

        return $coach;
    }

    /** @return array<string, mixed> */
    private function completeProfile(string $name): array
    {
        return [
            'display_name' => $name, 'phone' => '(951) 555-0123', 'sports' => [User::SPORTS[0]],
            'specialties' => [Coach::SPECIALTIES[0]], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'ages' => 'Ages 8-12', 'rate' => 45,
            'towns' => [Town::query()->where('name', 'Temecula')->value('id')],
        ];
    }

    public function test_a_new_coach_goes_live_as_soon_as_their_profile_is_complete(): void
    {
        $coach = $this->coach('Coach Gabe');

        $this->get('/coaches/coach-gabe')->assertNotFound();
        $this->actingAs($coach->user)->get('/coach/profile')->assertOk()
            ->assertSee('save to go live on Find a Coach', false)
            ->assertDontSee('admin can approve');

        $this->actingAs($coach->user)->put('/coach/profile', $this->completeProfile('Coach Gabe'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Profile saved. You’re now live on Find a Coach, so families can find and book you.');

        $this->assertSame('active', $coach->fresh()->status);
        auth()->logout();
        $this->get('/coaches/coach-gabe')->assertOk();
        $this->get('/find-a-coach')->assertOk()->assertSee('Coach Gabe');

        Mail::assertSent(CoachPendingReviewMail::class, function (CoachPendingReviewMail $mail) {
            return $mail->hasTo('admin-inbox@example.test')
                && $mail->live
                && $mail->envelope()->subject === 'New coach live on Find a Coach: Coach Gabe'
                && str_contains($mail->render(), 'pause them from the Coaches page');
        });
        Mail::assertSent(CoachStatusChangedMail::class, fn ($mail) => $mail->hasTo($coach->user->email));
    }

    public function test_saving_again_once_live_sends_nothing_new(): void
    {
        $coach = $this->coach('Coach Lee', 'active');

        $this->actingAs($coach->user)->put('/coach/profile', $this->completeProfile('Coach Lee'))
            ->assertSessionHas('success', 'Profile updated. Your Find a Coach card is live.');

        Mail::assertNotSent(CoachPendingReviewMail::class);
        Mail::assertNotSent(CoachStatusChangedMail::class);
    }

    public function test_a_paused_coach_stays_hidden_until_an_admin_turns_them_back_on(): void
    {
        $coach = $this->coach('Coach Paused', 'paused');

        $this->actingAs($coach->user)->put('/coach/profile', $this->completeProfile('Coach Paused'))
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', fn ($message) => str_contains($message, 'paused'));

        $this->assertSame('paused', $coach->fresh()->status);
        Mail::assertNotSent(CoachPendingReviewMail::class);
        auth()->logout();
        $this->get('/coaches/coach-paused')->assertNotFound();
    }

    public function test_approval_can_be_switched_back_on(): void
    {
        config(['coachnow.coaches.require_approval' => true]);
        $coach = $this->coach('Coach Waiting');

        $this->actingAs($coach->user)->put('/coach/profile', $this->completeProfile('Coach Waiting'))
            ->assertSessionHas('success', 'Profile saved. An admin will review and approve your listing.');

        $this->assertSame('pending', $coach->fresh()->status);
        Mail::assertNotSent(CoachPendingReviewMail::class);
    }

    public function test_signing_up_says_they_go_live_once_the_profile_is_done(): void
    {
        // With no new sign-up email, the admin still hears about new coaches.
        config(['coachnow.signup_alert_emails' => 'off']);
        $this->post('/register', [
            'name' => 'Gabe Rivera', 'email' => 'gabe-'.Str::random(5).'@example.test', 'phone' => '(951) 555-0142',
            'password' => 'password123', 'password_confirmation' => 'password123', 'role' => 'coach', 'sport' => User::SPORTS[0],
            'specialty' => Coach::SPECIALTIES[0], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'bio' => 'I coach.',
        ])->assertRedirect('/coach/profile')
            ->assertSessionHas('success', 'Welcome! Finish your profile and you’ll go live on Find a Coach as soon as you save it.');

        Mail::assertSent(CoachPendingReviewMail::class, fn ($mail) => $mail->hasTo('admin-inbox@example.test')
            && ! $mail->live
            && $mail->envelope()->subject === 'New coach signed up: Coach Gabe'
            && str_contains($mail->render(), 'go live on Find a Coach automatically'));
    }

    public function test_admin_can_still_pause_and_reactivate_a_coach(): void
    {
        $coach = $this->coach('Coach Gabe');
        $this->actingAs($coach->user)->put('/coach/profile', $this->completeProfile('Coach Gabe'));
        $this->assertSame('active', $coach->fresh()->status);

        $admin = new User;
        $admin->forceFill(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => User::ROLE_ADMIN, 'email_verified_at' => now()])->save();

        $this->actingAs($admin)->get('/admin')->assertOk()->assertSee('New Coaches Not Live Yet')->assertSee('Every new coach is live.');
        $this->patch("/admin/coaches/{$coach->id}/status", ['status' => 'paused'])->assertRedirect();
        $this->assertSame('paused', $coach->fresh()->status);
        $this->patch("/admin/coaches/{$coach->id}/status", ['status' => 'active'])->assertRedirect();
        $this->assertSame('active', $coach->fresh()->status);
    }
}
