<?php

namespace Tests\Feature;

use App\Mail\BookingConfirmedMail;
use App\Mail\CoachNewBookingMail;
use App\Models\Coach;
use App\Models\Location;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

/**
 * Lee's December list: real prices on the coach profile, a simpler Book a Session card,
 * no made-up "Available Today", emails naming the session type, and his contact details.
 */
class LeeProfileAndEmailFixesTest extends TestCase
{
    use RefreshDatabase;

    private Location $park;

    private Coach $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00:00', config('app.timezone')));
        config(['coachnow.payments.sample_mode' => false, 'coachnow.payments.fee_waived_until' => '2027-02-28']);
        $this->app->instance(StripeService::class, new FakeStripe);

        $this->park = Location::query()->create(['name' => 'Sommers Bend', 'slug' => 'sommers-bend', 'area' => 'Temecula, CA', 'distance_miles' => 1, 'status' => 'live']);

        $user = new User;
        $user->forceFill(['name' => 'Lee Coach', 'email' => 'lee@example.test', 'password' => 'password', 'role' => 'coach', 'phone' => '(951) 555-0199', 'email_verified_at' => now()])->save();
        $this->coach = new Coach;
        $this->coach->forceFill([
            'user_id' => $user->id, 'location_id' => $this->park->id, 'display_name' => 'Coach Lee', 'slug' => 'lee', 'status' => 'active', 'plan' => 'founding',
            'rate' => 60, 'group_rate' => 30, 'max_group_size' => 8, 'payment_instructions' => 'Venmo @lee', 'rating' => 5.0,
        ])->save();
        $this->coach->syncSportsAndSpecialties(['Soccer'], ['1-on-1 / Private Training', 'Group Training', 'Speed & Agility']);
        $this->coach->availabilitySlots()->create([
            'location_id' => $this->park->id, 'day_of_week' => 1, 'start_time' => '16:00', 'end_time' => '19:00', 'duration_minutes' => 60,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function parent(): User
    {
        $user = new User;
        $user->forceFill(['name' => 'Pat Parent', 'email' => 'pat@example.test', 'password' => 'password', 'role' => 'athlete', 'phone' => '(951) 555-0100', 'email_verified_at' => now()])->save();

        return $user;
    }

    public function test_the_profile_shows_the_prices_the_coach_set_and_only_their_services(): void
    {
        $page = $this->get('/coaches/lee')->assertOk();

        $page->assertSee('data-service-card="private"', false)
            ->assertSee('data-service-card="small-group"', false)
            ->assertSee('data-service-card="speed-agility"', false)
            ->assertDontSee('data-service-card="team"', false);
        $page->assertSee('$60', false)->assertSee('$30', false)->assertSee('per player')->assertSee('2–8 athletes')->assertSee('60 min');
        // The old made-up numbers: 67% and 3.3x the private rate.
        $page->assertDontSee('$40', false)->assertDontSee('$198', false);
    }

    public function test_team_training_has_no_invented_price(): void
    {
        $this->coach->syncSportsAndSpecialties(['Soccer'], ['1-on-1 / Private Training', 'Team Training']);

        $this->get('/coaches/lee')->assertOk()
            ->assertSee('data-service-card="team"', false)
            ->assertSee('Contact coach')
            ->assertDontSee('$198', false);
    }

    public function test_book_a_session_keeps_the_date_and_book_now_but_drops_type_and_time(): void
    {
        $page = $this->actingAs($this->parent())->get('/coaches/lee')->assertOk();

        $page->assertSee('Select Date')->assertSee('data-book-now', false)
            ->assertDontSee('Select Session Type')->assertDontSee('Choose a time')
            ->assertDontSee('Available Today');
        $page->assertSee('Starting at')->assertSee('$30', false);
    }

    public function test_book_now_opens_on_the_day_picked_on_the_profile(): void
    {
        $this->actingAs($this->parent());

        $this->get('/book/lee?date=2026-11-30')->assertOk()->assertSee('data-initial-date="2026-11-30"', false);
        $this->get('/book/lee?date=2026-11-01')->assertOk()->assertSee('data-initial-date=""', false); // past
        $this->get('/book/lee?date=nonsense')->assertOk()->assertSee('data-initial-date=""', false);
    }

    public function test_the_homepage_has_no_available_today_strip(): void
    {
        $this->get('/')->assertOk()->assertDontSee('Available Today')->assertDontSee('availabilityBar', false);
    }

    public function test_booking_emails_name_the_session_type_that_was_picked(): void
    {
        $this->actingAs($this->parent())->postJson('/api/bookings', [
            'coach' => 'lee', 'date' => '2026-11-30', 'time' => '16:00', 'location_id' => $this->park->id,
            'duration_minutes' => 60, 'session_type' => 'Speed & Agility',
        ])->assertCreated();

        Mail::assertSent(CoachNewBookingMail::class, function (CoachNewBookingMail $mail) {
            return str_starts_with($mail->envelope()->subject, 'New booking: Speed & Agility')
                && str_contains($mail->render(), 'New booking: Speed &amp; Agility')
                && ! str_contains($mail->render(), '1-on-1 session');
        });
        Mail::assertSent(BookingConfirmedMail::class, fn (BookingConfirmedMail $mail) => str_contains($mail->render(), 'Speed &amp; Agility'));
    }

    public function test_a_plain_private_booking_says_private_training(): void
    {
        $this->actingAs($this->parent())->postJson('/api/bookings', [
            'coach' => 'lee', 'date' => '2026-11-30', 'time' => '16:00', 'location_id' => $this->park->id, 'duration_minutes' => 60,
        ])->assertCreated();

        Mail::assertSent(CoachNewBookingMail::class, fn (CoachNewBookingMail $mail) => str_starts_with($mail->envelope()->subject, 'New booking: Private training (1-on-1)'));
    }

    public function test_footer_and_contact_page_show_the_configured_contact_details(): void
    {
        config(['coachnow.contact.email' => 'hello@example.test', 'coachnow.contact.phone' => '(951) 555-0142']);

        foreach (['/', '/contact'] as $url) {
            $this->get($url)->assertOk()
                ->assertSee('hello@example.test')->assertSee('(951) 555-0142')
                ->assertDontSee('(782) 444-6566')->assertDontSee('support@coachnow.com');
        }

        config(['coachnow.contact.phone' => null]);
        $this->get('/')->assertOk()->assertDontSee('data-contact-phone', false);
    }

    public function test_a_coach_without_real_reviews_shows_new_coach_instead_of_stars(): void
    {
        $this->coach->forceFill(['rating' => 5.0, 'reviews_count' => 0])->save();
        $this->coach->towns()->attach(\App\Models\Town::query()->where('slug', 'temecula')->value('id'));

        $this->get('/coaches/lee')->assertOk()
            ->assertSee('New coach')->assertSee('doesn’t have any reviews yet', false)
            ->assertDontSee('5.0')->assertDontSee('Athlete Review')->assertDontSee('Reviews (0)');

        $this->get('/find-a-coach')->assertOk()->assertSee('Coach Lee')->assertSee('New coach')->assertDontSee('(0 Reviews)');
        $this->get('/find-a-coach?rating=4')->assertOk()->assertDontSee('Coach Lee');

        $towns = $this->get('/')->assertOk()->viewData('homeTowns');
        $lee = collect($towns)->firstWhere('id', 'temecula')['coaches'][0];
        $this->assertNull($lee['rating']);
    }

    public function test_real_reviews_show_the_average_and_count(): void
    {
        $this->coach->forceFill(['rating' => 4.8, 'reviews_count' => 12])->save();

        $this->get('/coaches/lee')->assertOk()
            ->assertSee('4.8')->assertSee('(12 Reviews)')->assertSee('Reviews (12)')
            ->assertDontSee('New coach');
    }
}
