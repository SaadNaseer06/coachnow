<?php

namespace Tests\Feature;

use App\Models\Coach;
use App\Models\Location;
use App\Models\SessionReport;
use App\Models\Town;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Lee's player-side list: a photo in the dashboard circle, a Coach Reports box that always
 * opens (members see reports, everyone else the $10 membership offer), "What sport?" first
 * in the search, sports under each coach's name, and Gym / Personal Training as a sport.
 */
class LeePlayerPhotoReportsAndSportsTest extends TestCase
{
    use RefreshDatabase;

    private Location $park;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['coachnow.subscription.gate_features' => true, 'coachnow.subscription.price' => 10]);
        $this->park = Location::query()->create(['name' => 'Sommers Bend', 'slug' => 'sommers-bend', 'area' => 'Temecula, CA', 'distance_miles' => 1, 'status' => 'live']);
    }

    private function parent(string $email = 'pat@example.test', bool $member = false): User
    {
        $user = new User;
        $user->forceFill([
            'name' => 'Pat Parent', 'email' => $email, 'password' => 'password', 'role' => 'athlete', 'email_verified_at' => now(),
            'subscription_status' => $member ? 'active' : null,
            'subscription_ends_at' => $member ? now()->addMonth() : null,
        ])->save();

        return $user;
    }

    /** @param list<string> $sports */
    private function coach(string $name, string $slug, array $sports): Coach
    {
        $user = new User;
        $user->forceFill(['name' => $name, 'email' => $slug.'@example.test', 'password' => 'password', 'role' => 'coach', 'email_verified_at' => now()])->save();
        $coach = new Coach;
        $coach->forceFill([
            'user_id' => $user->id, 'location_id' => $this->park->id, 'display_name' => $name, 'slug' => $slug,
            'status' => 'active', 'plan' => 'founding', 'rate' => 60, 'ages' => 'Ages 8-14',
        ])->save();
        $coach->syncSportsAndSpecialties($sports, ['1-on-1 / Private Training']);

        return $coach;
    }

    private function report(Coach $coach, User $player, string $focus): SessionReport
    {
        return SessionReport::query()->create([
            'coach_id' => $coach->id, 'athlete_id' => $player->id, 'athlete_name' => $player->name,
            'focus' => $focus, 'went_well' => 'Strong first touch', 'needs_work' => 'Scanning', 'home_plan' => 'Wall passes',
            'shared_with_player' => true, 'shared_at' => now(),
        ]);
    }

    // ---- 1. Player photo ----

    public function test_a_parent_can_add_a_photo_and_it_is_saved_as_a_small_square(): void
    {
        $parent = $this->parent();

        $this->actingAs($parent)
            ->postJson(route('account.photo.update'), ['photo' => UploadedFile::fake()->image('kid.jpg', 1600, 1200)])
            ->assertOk()
            ->assertJsonPath('message', 'Photo saved.');

        $parent->refresh();
        $this->assertNotNull($parent->photo_path);
        Storage::disk('local')->assertExists($parent->photo_path);
        [$width, $height, $type] = getimagesizefromstring(Storage::disk('local')->get($parent->photo_path));
        $this->assertSame([480, 480, IMAGETYPE_JPEG], [$width, $height, $type]);

        $this->actingAs($parent)->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('data-player-photo-img', false)
            ->assertSee('Change photo');

        $photo = $this->actingAs($parent)->get(route('account.photo.show'))
            ->assertOk()
            ->assertHeader('Content-Type', 'image/jpeg');
        $cache = (string) $photo->headers->get('Cache-Control');
        $this->assertStringContainsString('private', $cache);
        $this->assertStringNotContainsString('public', $cache);
    }

    public function test_a_sideways_phone_photo_is_turned_upright(): void
    {
        // A landscape JPEG, red on the left and blue on the right, tagged "rotate 90° clockwise"
        // the way phones save portrait shots. Upright, red is on top and blue at the bottom.
        $image = imagecreatetruecolor(300, 200);
        imagefilledrectangle($image, 0, 0, 149, 199, imagecolorallocate($image, 255, 0, 0));
        imagefilledrectangle($image, 150, 0, 299, 199, imagecolorallocate($image, 0, 0, 255));
        ob_start();
        imagejpeg($image, null, 95);
        $jpeg = (string) ob_get_clean();

        $tiff = "MM\x00\x2A\x00\x00\x00\x08"."\x00\x01"."\x01\x12\x00\x03\x00\x00\x00\x01\x00\x06\x00\x00"."\x00\x00\x00\x00";
        $exif = "Exif\x00\x00".$tiff;
        $tagged = substr($jpeg, 0, 2)."\xFF\xE1".pack('n', strlen($exif) + 2).$exif.substr($jpeg, 2);
        $file = tempnam(sys_get_temp_dir(), 'cn').'.jpg';
        file_put_contents($file, $tagged);
        $this->assertSame(6, (int) (exif_read_data($file)['Orientation'] ?? 0), 'test photo should carry the rotate tag');

        $parent = $this->parent();
        $this->actingAs($parent)
            ->postJson(route('account.photo.update'), ['photo' => new UploadedFile($file, 'portrait.jpg', 'image/jpeg', null, true)])
            ->assertOk();

        $saved = imagecreatefromstring(Storage::disk('local')->get($parent->refresh()->photo_path));
        $top = imagecolorsforindex($saved, imagecolorat($saved, 100, 10));
        $bottom = imagecolorsforindex($saved, imagecolorat($saved, 100, 190));
        $this->assertGreaterThan(200, $top['red'], 'red should be on top');
        $this->assertGreaterThan(200, $bottom['blue'], 'blue should be at the bottom');
        // Nothing from the phone's metadata is kept.
        $this->assertStringNotContainsString('Exif', Storage::disk('local')->get($parent->photo_path));
        @unlink($file);
    }

    public function test_the_dashboard_offers_to_add_a_photo_from_the_camera_or_library(): void
    {
        $this->actingAs($this->parent())->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('accept="image/*"', false)
            ->assertDontSee('capture=', false) // no capture attribute: phones offer camera AND library
            ->assertSee('Add a photo')
            ->assertSee('data-player-photo-initials', false);
    }

    public function test_photos_are_private_to_the_account(): void
    {
        $owner = $this->parent();
        $this->actingAs($owner)->postJson(route('account.photo.update'), ['photo' => UploadedFile::fake()->image('kid.png', 600, 600)])->assertOk();

        // Another parent only ever gets their own (missing) photo, and guests are sent to log in.
        $this->actingAs($this->parent('other@example.test'))->get(route('account.photo.show'))->assertNotFound();
        auth()->logout();
        $this->get(route('account.photo.show'))->assertRedirect(route('login'));
    }

    public function test_files_that_are_not_photos_are_refused(): void
    {
        $parent = $this->parent();

        $this->actingAs($parent)
            ->postJson(route('account.photo.update'), ['photo' => UploadedFile::fake()->create('notes.pdf', 20, 'application/pdf')])
            ->assertStatus(422)
            ->assertJsonValidationErrors('photo');

        $this->assertNull($parent->refresh()->photo_path);
    }

    public function test_replacing_or_removing_a_photo_deletes_the_old_file(): void
    {
        $parent = $this->parent();
        $this->actingAs($parent)->postJson(route('account.photo.update'), ['photo' => UploadedFile::fake()->image('one.jpg', 500, 500)])->assertOk();
        $first = $parent->refresh()->photo_path;

        $this->actingAs($parent)->postJson(route('account.photo.update'), ['photo' => UploadedFile::fake()->image('two.jpg', 500, 500)])->assertOk();
        $second = $parent->refresh()->photo_path;
        Storage::disk('local')->assertMissing($first);
        Storage::disk('local')->assertExists($second);

        $this->actingAs($parent)->deleteJson(route('account.photo.destroy'))->assertOk();
        $this->assertNull($parent->refresh()->photo_path);
        Storage::disk('local')->assertMissing($second);
    }

    // ---- 2. Coach Reports pop-up ----

    public function test_non_members_get_the_membership_pop_up_and_never_the_report_text(): void
    {
        $parent = $this->parent();
        $this->report($this->coach('Coach Lee', 'lee', ['Soccer']), $parent, 'Secret focus text');

        $this->actingAs($parent)->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('data-reports-panel', false)
            ->assertSee('data-reports-open', false)
            ->assertSee('To receive and view reports from your coach, become a CoachNear member for $10 per month.', false)
            ->assertSee('Become a Member')
            ->assertSee(route('subscription.checkout'), false)
            ->assertDontSee('Secret focus text');
    }

    public function test_members_without_reports_can_still_open_the_box(): void
    {
        $this->actingAs($this->parent(member: true))->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('data-reports-panel', false)
            ->assertSee('data-reports-open', false)
            ->assertSee('No reports yet')
            ->assertDontSee('To receive and view reports from your coach', false);
    }

    public function test_members_see_all_their_reports_in_the_pop_up(): void
    {
        $parent = $this->parent(member: true);
        $coach = $this->coach('Coach Lee', 'lee', ['Soccer']);
        $this->report($coach, $parent, 'Older focus');
        $this->report($coach, $parent, 'Newest focus');

        $this->actingAs($parent)->get(route('player-dashboard'))
            ->assertOk()
            ->assertSee('View reports (2)')
            ->assertSee('Older focus')
            ->assertSee('Newest focus');
    }

    // ---- 3. Sport first in search, sports under the coach's name ----

    public function test_the_home_search_asks_what_sport_then_where_then_when(): void
    {
        $html = $this->get('/')->assertOk()->getContent();

        $sport = strpos($html, 'What sport?');
        $where = strpos($html, 'Where?');
        $when = strpos($html, 'When?');
        $this->assertNotFalse($sport);
        $this->assertTrue($sport < $where && $where < $when, 'Order should be What sport?, Where?, When?');
        $this->assertStringContainsString('Select a sport', $html);
        $this->assertStringContainsString('Town, city, or ZIP', $html);
        $this->assertStringContainsString('Pick a date', $html);
    }

    public function test_home_town_coach_cards_carry_the_coachs_sports(): void
    {
        $coach = $this->coach('Coach Lee', 'lee', ['Soccer', 'Gym / Personal Training']);
        $town = Town::query()->firstOrCreate(['slug' => 'temecula'], ['name' => 'Temecula', 'sort_order' => 1]);
        $coach->towns()->attach($town->id);

        // Town cards are drawn from JSON in the page (@json escapes "·" and "/").
        $this->get('/')->assertOk()
            ->assertSee('"sports":'.json_encode('Soccer · Gym / Personal Training'), false);
    }

    public function test_find_a_coach_lists_sports_under_the_name_and_matches_any_of_them(): void
    {
        $this->coach('Coach Lee', 'lee', ['Soccer', 'Gym / Personal Training']);
        $this->coach('Coach Bo', 'bo', ['Basketball']);

        $this->get('/find-a-coach')->assertOk()
            ->assertSee('data-coach-sports', false)
            ->assertSee('Soccer · Gym / Personal Training')
            ->assertSee('Basketball');

        // Gym is Lee's second sport: the filter still finds him.
        $this->get('/find-a-coach?sport=gym-personal-training')->assertOk()
            ->assertSee('Coach Lee')
            ->assertDontSee('Coach Bo');
    }

    // ---- 4. Gym / Personal Training ----

    public function test_gym_personal_training_is_a_sport_everywhere_it_is_chosen(): void
    {
        $this->assertContains('Gym / Personal Training', User::SPORTS);
        $this->assertSame('gym-personal-training', User::sportFilterValue('Gym / Personal Training'));
        // Existing search links keep working.
        $this->assertSame('american-football', User::sportFilterValue('American Football'));
        $this->assertSame('fitness', User::sportFilterValue('Performance & Speed'));

        $this->get('/')->assertSee('<option value="gym-personal-training">Gym / Personal Training</option>', false);
        $this->get('/find-a-coach')->assertSee('Gym / Personal Training');
    }
}
