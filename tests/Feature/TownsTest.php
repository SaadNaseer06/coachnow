<?php

namespace Tests\Feature;

use App\Models\Coach;
use App\Models\CoachAvailabilitySlot;
use App\Models\Location;
use App\Models\Town;
use App\Models\User;
use App\Services\NominatimGeocoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee's "Find Local Coaches": families pick a town, coaches tick the towns they cover,
 * and the exact field stays on each session.
 */
class TownsTest extends TestCase
{
    use RefreshDatabase;

    private Location $park;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        // Never call the real map service from a test.
        $this->mock(NominatimGeocoder::class, fn ($mock) => $mock->shouldReceive('geocode')->andReturn(['lat' => 33.7, 'lng' => -117.3, 'label' => 'test']));

        $this->park = Location::query()->create([
            'name' => 'Sommers Bend', 'slug' => 'sommers-bend', 'area' => 'Temecula, CA', 'distance_miles' => 1, 'status' => 'live',
            'latitude' => 33.4936, 'longitude' => -117.1484,
        ]);
    }

    private function town(string $name): Town
    {
        return Town::query()->where('name', $name)->firstOrFail();
    }

    private function coach(string $name, array $towns = [], string $status = 'active', ?Location $park = null): Coach
    {
        static $phone = 100;
        $phone++;

        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(5).'@example.test', 'password' => 'password',
            'role' => User::ROLE_COACH, 'phone' => '(951) 555-0'.$phone, 'email_verified_at' => now(),
        ])->save();

        $coach = new Coach;
        $coach->forceFill([
            'user_id' => $user->id, 'location_id' => $park?->id, 'display_name' => $name, 'slug' => Str::slug($name),
            'status' => $status, 'plan' => 'founding', 'rate' => 40, 'sport' => 'Soccer', 'specialty' => Coach::SPECIALTIES[0],
            'experience' => Coach::EXPERIENCE_OPTIONS[0], 'ages' => 'Ages 8-12',
        ])->save();
        $coach->towns()->sync(collect($towns)->map(fn ($t) => $this->town($t)->id)->all());

        return $coach;
    }

    private function admin(): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Admin', 'email' => 'admin-'.Str::random(5).'@example.test', 'password' => 'password',
            'role' => User::ROLE_ADMIN, 'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    public function test_lees_eight_towns_are_set_up_in_his_order(): void
    {
        $this->assertSame(
            ['Temecula', 'Murrieta', 'Menifee', 'Lake Elsinore', 'Wildomar', 'Winchester', 'French Valley', 'Fallbrook'],
            Town::query()->ordered()->pluck('name')->all()
        );
    }

    public function test_existing_coaches_get_the_town_their_primary_park_is_in(): void
    {
        $lee = $this->coach('Coach Lee', park: $this->park);
        $nearMurrieta = Location::query()->create([
            'name' => 'Unnamed Field', 'slug' => 'unnamed-field', 'area' => '123 Some Rd', 'status' => 'coach',
            'latitude' => 33.556, 'longitude' => -117.21,
        ]);
        $other = $this->coach('Coach Far', park: $nearMurrieta);
        $alreadyPlaced = $this->coach('Coach Placed', ['Fallbrook'], park: $this->park);

        $this->assertSame(2, Town::placeCoachesByPrimaryPark());

        $this->assertSame(['Temecula'], $lee->fresh()->townNames());
        $this->assertSame(['Murrieta'], $other->fresh()->townNames());
        $this->assertSame(['Fallbrook'], $alreadyPlaced->fresh()->townNames());
    }

    public function test_coach_ticks_one_or_more_towns_on_their_profile(): void
    {
        $coach = $this->coach('Coach Ceja');

        $this->actingAs($coach->user)->get('/coach/profile')->assertOk()
            ->assertSee('Towns you coach in')
            ->assertSee('Lake Elsinore')
            ->assertDontSee('Primary park');

        $profile = [
            'display_name' => 'Coach Ceja', 'phone' => '(951) 555-0123', 'sports' => [User::SPORTS[0]],
            'specialties' => [Coach::SPECIALTIES[0]], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'ages' => 'Ages 8-12', 'rate' => 45,
        ];

        $this->actingAs($coach->user)->put('/coach/profile', $profile)->assertSessionHasErrors('towns');

        $this->actingAs($coach->user)->put('/coach/profile', $profile + [
            'towns' => [$this->town('Lake Elsinore')->id, $this->town('Wildomar')->id],
        ])->assertSessionHasNoErrors();

        $coach = $coach->fresh();
        $this->assertSame(['Lake Elsinore', 'Wildomar'], $coach->townNames());
        $this->assertTrue($coach->isReadyForListing());
        $this->assertNotContains('Towns you coach in', $coach->missingListingFields());
    }

    public function test_a_coach_without_a_town_is_not_ready_to_list(): void
    {
        $coach = $this->coach('Coach New', park: $this->park);

        $this->assertFalse($coach->isReadyForListing());
        $this->assertContains('Towns you coach in', $coach->missingListingFields());
    }

    public function test_home_page_shows_towns_with_the_active_coaches_who_cover_them(): void
    {
        $this->coach('Coach Ceja', ['Lake Elsinore']);
        $this->coach('Coach Paused', ['Lake Elsinore'], status: 'paused');

        $response = $this->get('/')->assertOk()
            ->assertSee('Find Coaches')
            ->assertSee('in Your Town', false)
            ->assertDontSee('EXPLORE LOCAL PARKS');

        $towns = collect($response->viewData('homeTowns'))->keyBy('name');
        $this->assertCount(8, $towns);
        $this->assertSame(['Coach Ceja'], collect($towns['Lake Elsinore']['coaches'])->pluck('name')->all());
        $this->assertSame([], $towns['Fallbrook']['coaches']);
    }

    public function test_find_a_coach_by_town_lists_only_coaches_in_that_town(): void
    {
        $this->coach('Coach Ceja', ['Lake Elsinore', 'Wildomar']);
        $this->coach('Coach Lee', ['Temecula']);

        foreach (['Lake Elsinore', 'lake elsinore, CA'] as $query) {
            $this->get('/find-a-coach?'.http_build_query(['location' => $query]))->assertOk()
                ->assertSee('Coaches in Lake Elsinore')
                ->assertSee('Coach Ceja')
                ->assertDontSee('Coach Lee');
        }

        $this->get('/find-a-coach?location=Fallbrook')->assertOk()
            ->assertSee('No coaches in Fallbrook yet')
            ->assertDontSee('Coach Ceja');

        // The search box suggests every town.
        $this->get('/find-a-coach')->assertOk()->assertSee('<option value="French Valley">', false);
    }

    public function test_near_me_measures_distance_from_the_coachs_towns(): void
    {
        $this->coach('Coach Ceja', ['Lake Elsinore']);

        $response = $this->get('/find-a-coach?'.http_build_query(['lat' => 33.668, 'lng' => -117.327]))->assertOk()
            ->assertSee('Coach Ceja')
            ->assertSee('0.0 miles away · Lake Elsinore');

        $this->assertSame(25, $response->viewData('effectiveRadius'));
    }

    public function test_coach_profile_shows_towns_and_the_fields_from_their_weekly_times(): void
    {
        $coach = $this->coach('Coach Ceja', ['Lake Elsinore', 'Wildomar']);
        $field = Location::query()->create([
            'name' => 'Heritage Field', 'slug' => 'heritage-field', 'area' => '1 Main St, Lake Elsinore, CA', 'status' => 'coach', 'coach_id' => $coach->id,
        ]);
        CoachAvailabilitySlot::query()->create([
            'coach_id' => $coach->id, 'location_id' => $field->id, 'day_of_week' => 2, 'start_time' => '16:00', 'end_time' => '18:00',
            'duration_minutes' => 60, 'is_active' => true,
        ]);

        $this->get(route('coach-profile', $coach))->assertOk()
            ->assertSee('Lake Elsinore · Wildomar')
            ->assertSee('Lake Elsinore, Wildomar')
            ->assertSee('Heritage Field');
    }

    public function test_admin_adds_and_removes_towns(): void
    {
        $admin = $this->admin();

        $this->actingAs($admin)->get('/admin/locations')->assertOk()->assertSee('Towns')->assertSee('Lake Elsinore');

        $this->actingAs($admin)->post('/admin/towns', ['town_name' => 'canyon lake, CA'])->assertRedirect('/admin/locations');
        $canyonLake = Town::query()->where('name', 'Canyon Lake')->firstOrFail();
        $this->assertSame('canyon-lake', $canyonLake->slug);
        $this->assertSame(9, $canyonLake->sort_order);
        $this->assertNotNull($canyonLake->latitude);

        $this->actingAs($admin)->from('/admin/locations')->post('/admin/towns', ['town_name' => 'Temecula'])
            ->assertSessionHasErrorsIn('town', 'town_name');

        $coach = $this->coach('Coach Ceja', ['Lake Elsinore', 'Wildomar']);
        $this->actingAs($admin)->delete('/admin/towns/'.$this->town('Wildomar')->id)->assertRedirect('/admin/locations');

        $this->assertNull(Town::query()->where('name', 'Wildomar')->first());
        $this->assertSame(['Lake Elsinore'], $coach->fresh()->townNames());
    }

    public function test_admin_sets_a_coachs_towns_and_filters_the_coach_list_by_town(): void
    {
        $admin = $this->admin();
        $coach = $this->coach('Coach Ceja', ['Temecula']);
        $this->coach('Coach Lee', ['Temecula']);

        $this->actingAs($admin)->from('/admin/coaches')->patch(route('admin.coaches.update', $coach), [
            'display_name' => 'Coach Ceja', 'towns' => [$this->town('Lake Elsinore')->id, $this->town('Menifee')->id],
            'sport' => User::SPORTS[0], 'specialty' => Coach::SPECIALTIES[0], 'rate' => 40, 'status' => 'active',
            'plan' => array_key_first(Coach::PLANS), 'approval_status' => 'none', 'background_check_status' => 'none',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['Menifee', 'Lake Elsinore'], $coach->fresh()->townNames());

        $this->actingAs($admin)->get('/admin/coaches?town_id='.$this->town('Lake Elsinore')->id)->assertOk()
            ->assertSee('Coach Ceja')
            ->assertDontSee('Coach Lee');
    }
}
