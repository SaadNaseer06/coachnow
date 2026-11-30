<?php

namespace Tests\Feature;

use App\Models\Coach;
use App\Models\CoachGroupSession;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Small changes and bugs from Lee's testing at the end of November.
 */
class LeeTestingFixesTest extends TestCase
{
    use RefreshDatabase;

    private Location $park;

    private Coach $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-11-30 09:00:00', config('app.timezone')));
        config(['coachnow.subscription.gate_features' => true, 'coachnow.payments.sample_mode' => true]);

        $this->park = Location::query()->create(['name' => 'Birdsall', 'slug' => 'birdsall', 'area' => 'Murrieta, CA', 'distance_miles' => 1, 'status' => 'live', 'latitude' => 33.5539, 'longitude' => -117.2139]);
        $user = new User;
        $user->forceFill(['name' => 'Lee Coach', 'email' => 'lee-'.Str::random(5).'@example.test', 'password' => 'password', 'role' => 'coach', 'phone' => '(951) 555-0199', 'email_verified_at' => now()])->save();
        $this->coach = new Coach;
        $this->coach->forceFill(['user_id' => $user->id, 'location_id' => $this->park->id, 'display_name' => 'Coach Lee', 'slug' => 'lee', 'status' => 'active', 'plan' => 'founding', 'rate' => 40])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function group(string $date, ?Location $where = null, string $type = 'Group'): CoachGroupSession
    {
        return CoachGroupSession::query()->create([
            'coach_id' => $this->coach->id, 'location_id' => ($where ?? $this->park)->id, 'session_type' => $type, 'sport' => 'Soccer',
            'session_date' => $date, 'session_time' => '16:00', 'duration_minutes' => 60, 'max_players' => 6,
            'status' => 'open', 'is_public' => true, 'age_range' => 'Ages 10-13', 'price_per_player' => 25,
        ]);
    }

    private function parent(): User
    {
        $user = new User;
        $user->forceFill(['name' => 'Pat Parent', 'email' => 'pat-'.Str::random(5).'@example.test', 'password' => 'password', 'role' => 'athlete', 'phone' => '(951) 555-0100', 'email_verified_at' => now(), 'subscription_status' => 'active', 'subscription_ends_at' => now()->addMonth()])->save();

        return $user;
    }

    public function test_open_group_sessions_two_to_eight_weeks_ahead_are_listed(): void
    {
        $this->group('2026-12-15', type: 'In two weeks');
        $this->group('2027-01-19', type: 'In seven weeks');
        $this->group('2027-02-02', type: 'In nine weeks');

        $this->get('/training-near-you')->assertOk()
            ->assertSee('In two weeks')
            ->assertSee('In seven weeks')
            ->assertDontSee('In nine weeks')
            ->assertSee('next 8 weeks');
    }

    public function test_a_field_the_coach_typed_in_still_shows_when_parents_search_nearby(): void
    {
        $crownValley = Location::query()->create(['name' => 'Crown Valley', 'slug' => 'crown-valley', 'status' => 'coach', 'coach_id' => $this->coach->id]);
        $this->group('2026-12-08', $crownValley, 'At Crown Valley');
        $this->group('2026-12-09', type: 'At Birdsall');

        $page = $this->get('/training-near-you?lat=33.55&lng=-117.21&radius=5')->assertOk()
            ->assertSee('At Crown Valley')
            ->assertSee('At Birdsall');
        // Nearby places with a known distance come first.
        $html = $page->getContent();
        $this->assertLessThan(strpos($html, 'At Crown Valley'), strpos($html, 'At Birdsall'));
    }

    public function test_training_history_lets_the_list_scroll_on_its_own(): void
    {
        $this->actingAs($this->parent())->get('/player-dashboard')->assertOk()
            ->assertSee('data-player-history data-lenis-prevent', false);
    }

    public function test_dashboard_request_and_group_sections_start_closed_and_hide_finished_requests(): void
    {
        $parent = $this->parent();
        $make = fn (string $status, string $type) => SessionRequest::query()->forceCreate([
            'reference' => 'SR-'.Str::upper(Str::random(6)), 'requester_id' => $parent->id, 'status' => $status,
            'location_name' => 'Birdsall', 'session_date' => '2026-12-20', 'session_time' => '17:00', 'session_type' => $type,
            'sport' => 'Soccer', 'max_players' => 3,
        ]);
        $make('open', 'Still open request');
        $make('confirmed', 'Confirmed request');
        $make('expired', 'Expired request');
        $make('cancelled', 'Cancelled request');

        $this->actingAs($parent)->get('/player-dashboard')->assertOk()
            ->assertSee('Still open request')
            ->assertSee('Confirmed request')
            ->assertDontSee('Expired request')
            ->assertDontSee('Cancelled request')
            ->assertSee('aria-controls="my-requests-body"', false)
            ->assertSee('<div id="my-requests-body" class="player-collapse__body" hidden>', false)
            ->assertSee('aria-controls="my-groups-body"', false)
            ->assertSee('id="my-groups-body" class="player-collapse__body space-y-3" hidden', false)
            ->assertSee('My session requests <span class="player-collapse__count">(2)</span>', false)
            // Upcoming bookings stay open.
            ->assertSee('My upcoming bookings');
    }

    public function test_players_can_repeat_any_number_of_weeks_from_2_to_12(): void
    {
        $page = $this->actingAs($this->parent())->get('/book/lee')->assertOk();
        foreach (range(2, 12) as $weeks) {
            $page->assertSee('<option value="'.$weeks.'"', false);
        }
        $page->assertSee('<option value="4" selected', false);
    }

    public function test_the_five_new_sports_are_offered(): void
    {
        foreach (['Golf', 'American Football', 'Volleyball', 'Swimming', 'Pickleball'] as $sport) {
            $this->assertContains($sport, User::SPORTS);
        }

        $this->actingAs($this->coach->user)->get('/coach/profile')->assertOk()->assertSee('value="Pickleball"', false)->assertSee('value="American Football"', false);
        $this->get('/find-a-coach')->assertOk()->assertSee('Volleyball');
    }
}
