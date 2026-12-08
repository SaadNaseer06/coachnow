<?php

namespace Tests\Feature;

use App\Models\Booking;
use App\Models\Coach;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\Town;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee, Dec 9: Founding Coach badges, complimentary (and lifetime) memberships, and removing
 * duplicate or unwanted player and coach accounts from the admin area.
 */
class AdminFoundingAndMembershipsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Storage::fake('public');
        Carbon::setTestNow(Carbon::parse('2026-11-13 09:00:00', config('app.timezone')));
        config(['coachnow.subscription.gate_features' => true, 'coachnow.payments.sample_mode' => true]);
        Location::query()->create([
            'name' => 'Test Park', 'slug' => 'test-park', 'area' => 'Temecula, CA', 'distance_miles' => 1, 'status' => 'live',
            'latitude' => 33.4936, 'longitude' => -117.1484,
        ]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    private function user(string $role, string $name, ?string $phone = '(951) 555-0100'): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(5).'@example.test', 'password' => 'password',
            'role' => $role, 'phone' => $phone, 'email_verified_at' => now(),
        ])->save();

        return $user;
    }

    private function coach(string $name = 'Coach Gabe'): Coach
    {
        $coach = new Coach;
        $coach->forceFill([
            'user_id' => $this->user(User::ROLE_COACH, $name, '(951) 555-0199')->id,
            'location_id' => Location::query()->value('id'),
            'display_name' => $name, 'slug' => Str::slug($name), 'status' => 'active', 'plan' => 'trial', 'rate' => 60,
            'sport' => 'Soccer', 'specialty' => Coach::SPECIALTIES[0], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'ages' => 'All ages',
        ])->save();
        $coach->towns()->sync([Town::query()->where('name', 'Temecula')->value('id')]);

        return $coach;
    }

    private function admin(): User
    {
        return $this->user(User::ROLE_ADMIN, 'Lee Admin');
    }

    public function test_an_admin_gives_and_removes_the_founding_coach_badge_shown_everywhere(): void
    {
        $gabe = $this->coach();
        $admin = $this->admin();

        $this->actingAs($admin)->from('/admin/coaches')->patch("/admin/coaches/{$gabe->id}/founding", ['founding' => 1])
            ->assertRedirect('/admin/coaches')->assertSessionHas('success', 'Coach Gabe is now a Founding Coach.');
        $this->assertTrue($gabe->fresh()->isFoundingCoach());
        $this->assertSame('2026-11-13', $gabe->fresh()->founding_coach_at->toDateString());
        $this->actingAs($admin)->get('/admin/coaches')->assertOk()->assertSee('Founding Coach since Nov 13, 2026')->assertSee('Remove Founding badge');

        auth()->logout();
        $this->get('/find-a-coach')->assertOk()->assertSee('data-founding-coach', false);
        $this->get('/coaches/coach-gabe')->assertOk()->assertSee('data-founding-coach', false);
        $card = collect(collect($this->get('/')->viewData('homeTowns'))->firstWhere('name', 'Temecula')['coaches'])->firstWhere('name', 'Coach Gabe');
        $this->assertTrue($card['founding']);
        $this->assertStringContainsString('coach.founding', file_get_contents(public_path('assets/js/index.js')));

        $this->actingAs($admin)->patch("/admin/coaches/{$gabe->id}/founding", ['founding' => 0])->assertSessionHas('success');
        $this->assertFalse($gabe->fresh()->isFoundingCoach());
        auth()->logout();
        $this->get('/find-a-coach')->assertOk()->assertDontSee('data-founding-coach', false);
    }

    public function test_complimentary_memberships_last_a_chosen_time_or_a_lifetime(): void
    {
        $admin = $this->admin();
        $family = $this->user(User::ROLE_ATHLETE, 'Underwood Family');

        $this->actingAs($admin)->from('/admin/athletes')->post("/admin/athletes/{$family->id}/complimentary", ['duration' => '3'])
            ->assertSessionHas('success', 'Underwood Family has a complimentary membership until Feb 13, 2027.');
        $family->refresh();
        $this->assertTrue($family->hasActiveSubscription());
        $this->assertSame('2027-02-13', $family->membership_complimentary_until->toDateString());
        $this->actingAs($admin)->get('/admin/athletes')->assertSee('Complimentary until Feb 13, 2027');

        Carbon::setTestNow(Carbon::parse('2027-02-14 09:00:00', config('app.timezone')));
        $this->assertFalse($family->fresh()->hasActiveSubscription(), 'Ends by itself when the time is up.');

        $this->actingAs($admin)->post("/admin/athletes/{$family->id}/complimentary", ['duration' => 'lifetime'])
            ->assertSessionHas('success', 'Underwood Family has a lifetime complimentary membership.');
        $family->refresh();
        $this->assertNull($family->membership_complimentary_until);
        Carbon::setTestNow(Carbon::parse('2036-01-01 09:00:00', config('app.timezone')));
        $this->assertTrue($family->fresh()->hasActiveSubscription());

        $this->actingAs($admin)->post("/admin/athletes/{$family->id}/complimentary", ['duration' => 'end'])->assertSessionHas('success');
        $this->assertFalse($family->fresh()->hasActiveSubscription());

        $this->actingAs($admin)->post("/admin/athletes/{$family->id}/complimentary", ['duration' => '7'])->assertSessionHasErrors('duration');
    }

    public function test_a_coach_can_be_given_a_lifetime_membership(): void
    {
        $admin = $this->admin();
        $gabe = $this->coach();
        $gabe->forceFill(['plan' => 'standard'])->save();
        config(['coachnow.marketplace.launch_date' => '2026-01-01', 'coachnow.marketplace.free_months' => 3]);
        $this->assertFalse($gabe->hasMarketplaceAccess(), 'A paid-plan coach after the free window, not paying.');

        $this->actingAs($admin)->from('/admin/coaches')->post("/admin/coaches/{$gabe->id}/complimentary", ['duration' => 'lifetime'])
            ->assertSessionHas('success', 'Coach Gabe has a lifetime complimentary membership.');

        $this->assertTrue($gabe->fresh()->hasMarketplaceAccess(), 'Full coach access, never charged.');
        $this->assertTrue($gabe->fresh()->user->hasComplimentaryMembership());
        $this->actingAs($admin)->get('/admin/coaches')->assertSee('Lifetime member');
    }

    public function test_an_admin_removes_a_duplicate_coach_and_everything_it_made(): void
    {
        $admin = $this->admin();
        $dupe = $this->coach('Coach Gabe Duplicate');
        $dupe->forceFill(['photo_path' => UploadedFile::fake()->image('g.jpg', 400, 500)->store('coach-photos', 'public')])->save();
        $photo = $dupe->photo_path;
        $keep = $this->coach('Coach Lee');
        $parent = $this->user(User::ROLE_ATHLETE, 'Pat Parent', '(951) 555-0101');

        $reference = $this->actingAs($parent)->postJson('/api/session-requests', [
            'location_id' => 'test-park', 'location_name' => 'Test Park', 'session_date' => '2026-11-20', 'session_time' => '5:00 PM',
            'session_type' => 'Skills Training — Group Session', 'sport' => User::SPORTS[0], 'max_players' => 4,
        ])->assertCreated()->json('data.id');
        $this->actingAs($dupe->user)->postJson("/api/session-requests/{$reference}/accept", ['price_per_player' => 25])->assertOk();
        $session = SessionRequest::query()->where('reference', $reference)->sole();
        $player = $session->players()->sole();
        $this->actingAs($dupe->user)->postJson("/api/session-requests/{$reference}/players/{$player->id}/confirm")->assertOk();
        $this->assertSame(1, Booking::query()->where('coach_id', $dupe->id)->count());

        $this->actingAs($admin)->from('/admin/coaches')->delete("/admin/coaches/{$dupe->id}")
            ->assertRedirect('/admin/coaches')->assertSessionHasErrors('coach');
        $this->assertNotNull(Coach::query()->find($dupe->id), 'Upcoming sessions block removal.');

        Carbon::setTestNow(Carbon::parse('2026-11-25 09:00:00', config('app.timezone')));
        $this->actingAs($admin)->get('/admin/coaches')->assertOk()->assertSee('data-remove-coach', false);
        $this->actingAs($admin)->from('/admin/coaches')->delete("/admin/coaches/{$dupe->id}")
            ->assertRedirect('/admin/coaches')->assertSessionHas('success', 'Coach Gabe Duplicate’s account was removed, with 1 booking.');

        $this->assertNull(Coach::query()->find($dupe->id));
        $this->assertNull(User::query()->find($dupe->user_id));
        $this->assertSame(0, Booking::query()->where('coach_id', $dupe->id)->count());
        Storage::disk('public')->assertMissing($photo);
        $this->assertNotNull(Coach::query()->find($keep->id));
        $this->assertNotNull(User::query()->find($parent->id), 'The family stays.');
    }

    public function test_the_lists_show_sign_ins_and_possible_duplicates_and_only_admins_get_in(): void
    {
        $admin = $this->admin();
        $one = $this->user(User::ROLE_ATHLETE, 'Sam Smith', '(951) 555-0142');
        $this->user(User::ROLE_ATHLETE, 'Sam Smith Jr', '951-555-0142');
        $this->user(User::ROLE_ATHLETE, 'Alex Unique', '(951) 555-0177');

        $this->post('/login', ['email' => $one->email, 'password' => 'password'])->assertRedirect();
        $this->assertNotNull($one->fresh()->last_login_at);
        auth()->logout();

        $html = $this->actingAs($admin)->get('/admin/athletes')->assertOk()->getContent();
        $this->assertSame(2, substr_count($html, 'Possible duplicate'), 'Same phone number, written differently.');
        $this->assertStringContainsString('Last sign-in', $html);

        $gabe = $this->coach();
        $parent = $this->user(User::ROLE_ATHLETE, 'Pat Parent', '(951) 555-0101');
        $this->actingAs($parent)->patch("/admin/coaches/{$gabe->id}/founding", ['founding' => 1])->assertRedirect();
        $this->actingAs($parent)->delete("/admin/coaches/{$gabe->id}")->assertRedirect();
        $this->actingAs($parent)->post("/admin/coaches/{$gabe->id}/complimentary", ['duration' => 'lifetime'])->assertRedirect();
        $gabe->refresh();
        $this->assertFalse($gabe->isFoundingCoach());
        $this->assertFalse($gabe->user->hasComplimentaryMembership());
    }
}
