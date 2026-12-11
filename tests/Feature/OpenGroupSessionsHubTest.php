<?php

namespace Tests\Feature;

use App\Models\Coach;
use App\Models\CoachGroupSession;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\User;
use App\Services\TrainingNearYouService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Open Group Sessions is the one place to find group training: open groups (yellow),
 * requested sessions (red) and camps (purple), every distance unless a radius is picked.
 */
class OpenGroupSessionsHubTest extends TestCase
{
    use RefreshDatabase;

    private Location $birdsall;

    private Location $sommersBend;

    private Coach $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-12 09:00:00', config('app.timezone')));

        // Birdsall (Murrieta) and Sommers Bend (Temecula) are about 7 miles apart.
        $this->birdsall = Location::query()->create(['name' => 'Birdsall', 'slug' => 'birdsall', 'area' => 'Murrieta, CA', 'distance_miles' => 1, 'status' => 'live', 'latitude' => 33.5539, 'longitude' => -117.2139]);
        $this->sommersBend = Location::query()->create(['name' => 'Sommers Bend', 'slug' => 'sommers-bend', 'area' => 'Temecula, CA', 'distance_miles' => 8, 'status' => 'live', 'latitude' => 33.4795, 'longitude' => -117.0939]);

        $user = new User;
        $user->forceFill(['name' => 'Hub Coach', 'email' => 'hub-'.Str::random(5).'@example.test', 'password' => 'password', 'role' => 'coach', 'phone' => '(951) 555-0198', 'email_verified_at' => now()])->save();
        $this->coach = new Coach;
        $this->coach->forceFill(['user_id' => $user->id, 'location_id' => $this->birdsall->id, 'display_name' => 'Coach Hub', 'slug' => 'hub', 'status' => 'active', 'plan' => 'founding', 'rate' => 40])->save();
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function group(string $type, Location $where, string $date = '2026-12-19'): CoachGroupSession
    {
        return CoachGroupSession::query()->create([
            'coach_id' => $this->coach->id, 'location_id' => $where->id, 'session_type' => $type, 'sport' => 'Soccer',
            'session_date' => $date, 'session_time' => '16:00', 'duration_minutes' => 60, 'max_players' => 10,
            'status' => 'open', 'is_public' => true, 'age_range' => 'Ages 8-12', 'price_per_player' => 30,
        ]);
    }

    private function request(string $type = 'Hub Requested Group'): SessionRequest
    {
        $family = new User;
        $family->forceFill(['name' => 'Hub Parent', 'email' => 'hub-parent-'.Str::random(5).'@example.test', 'password' => 'password', 'role' => 'athlete', 'phone' => '(951) 555-0197', 'email_verified_at' => now()])->save();

        return SessionRequest::query()->forceCreate([
            'reference' => 'CN-'.random_int(1000, 9999), 'requester_id' => $family->id, 'status' => 'open',
            'location_id' => $this->birdsall->id, 'location_name' => 'Birdsall', 'session_date' => '2026-12-20', 'session_time' => '10:00',
            'session_type' => $type, 'sport' => 'Soccer', 'min_players' => 2, 'max_players' => 6,
        ]);
    }

    public function test_every_distance_shows_by_default_nearest_first(): void
    {
        $this->group('Hub Near Group', $this->birdsall);
        $this->group('Hub Far Camp', $this->sommersBend);

        $html = $this->get('/training-near-you?lat=33.5539&lng=-117.2139&location=Murrieta')->assertOk()
            ->assertSee('Hub Near Group')
            ->assertSee('Hub Far Camp')
            ->assertSee('nearest to Murrieta first')
            ->assertSee('<option value="any" selected>Any distance</option>', false)
            ->getContent();
        $this->assertLessThan(strpos($html, 'Hub Far Camp'), strpos($html, 'Hub Near Group'));

        // A radius the family picks still narrows the list.
        $this->get('/training-near-you?lat=33.5539&lng=-117.2139&location=Murrieta&radius=5')->assertOk()
            ->assertSee('Hub Near Group')
            ->assertDontSee('Hub Far Camp')
            ->assertSee('within 5 miles of Murrieta');
    }

    public function test_open_groups_requests_and_camps_each_have_their_own_colour(): void
    {
        $this->group('Hub Weekly Group', $this->birdsall);
        $this->group('Camp', $this->sommersBend);
        $this->group('Holiday Clinic', $this->birdsall, '2026-12-22');
        $this->request();

        $html = $this->get('/training-near-you')->assertOk()->getContent();

        $this->assertStringContainsString('class="tny-card is-group" data-category="group"', $html);
        $this->assertSame(2, substr_count($html, 'class="tny-card is-camp" data-category="camp"'), 'Camps and clinics are both purple.');
        $this->assertStringContainsString('class="tny-card is-requested" data-category="request"', $html);
        $this->assertSame(2, substr_count($html, 'tny-badge tny-badge--camp">Camp</span>'));
        $this->assertStringContainsString('tny-legend__dot--camp', $html);

        // Filter: all three together or one at a time, with counts.
        foreach (['all' => 4, 'group' => 1, 'request' => 1, 'camp' => 2] as $type => $count) {
            $this->assertMatchesRegularExpression('#data-tny-type="'.$type.'"[^>]*>.*?<span class="tny-type__count">'.$count.'</span>#s', $html);
        }
        $this->assertStringContainsString('class="tny-type is-active" data-tny-type="all" aria-pressed="true"', $html);
    }

    public function test_the_type_filter_starts_from_the_address(): void
    {
        $this->group('Hub Weekly Group', $this->birdsall);
        $this->group('Camp', $this->sommersBend);
        $this->request();

        $html = $this->get('/training-near-you?type=camp')->assertOk()->getContent();

        $this->assertStringContainsString('class="tny-type is-active" data-tny-type="camp" aria-pressed="true"', $html);
        $this->assertStringContainsString('<input type="hidden" name="type" id="tnyType" value="camp">', $html);
        $this->assertMatchesRegularExpression('#class="tny-card is-group" data-category="group"\s+hidden#', $html);
        $this->assertMatchesRegularExpression('#class="tny-card is-requested" data-category="request"\s+hidden#', $html);
        $this->assertMatchesRegularExpression('#class="tny-card is-camp" data-category="camp"\s*>#', $html);
        $this->assertMatchesRegularExpression('#<span id="tnyListedCount">1</span>#', $html);

        // Nothing of the chosen type: say so and offer all types.
        CoachGroupSession::query()->where('session_type', 'Camp')->delete();
        $this->get('/training-near-you?type=camp')->assertOk()
            ->assertSee('No <span id="tnyTypeEmptyName">camps</span>', false)
            ->assertSee('Show all types');

        // An unknown type falls back to all.
        $this->get('/training-near-you?type=bogus')->assertOk()
            ->assertSee('class="tny-type is-active" data-tny-type="all"', false);
    }

    public function test_the_homepage_shows_camps_in_purple_too(): void
    {
        $this->group('Camp', $this->sommersBend);
        $this->group('Hub Weekly Group', $this->birdsall);
        $this->request();

        $html = $this->get('/')->assertOk()->getContent();

        $this->assertStringContainsString('data-category="camp"', $html);
        $this->assertStringContainsString('shadow-[inset_3px_0_0_#a855f7]', $html);
        $this->assertStringContainsString('bg-purple-600 text-white text-[10px] font-semibold uppercase tracking-wide">Camp</span>', $html);
        $this->assertStringContainsString('data-category="group"', $html);
        $this->assertStringContainsString('data-category="request"', $html);
    }

    public function test_rows_carry_their_category(): void
    {
        $this->group('Summer Camp', $this->birdsall);
        $this->group('Small Group', $this->birdsall);
        $this->request();

        $rows = collect(app(TrainingNearYouService::class)->openSessions(null));

        $this->assertSame(['camp', 'group', 'request'], $rows->pluck('category')->sort()->values()->all());
        // Camps still book like any open group.
        $camp = $rows->firstWhere('category', 'camp');
        $this->assertSame('group', $camp['kind']);
        $this->assertTrue($camp['joinable']);
        $this->assertStringContainsString('group='.$camp['id'], $camp['book_url']);
    }
}
