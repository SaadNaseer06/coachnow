<?php

namespace Tests\Feature;

use App\Models\Coach;
use App\Models\Location;
use App\Models\Town;
use App\Models\User;
use App\Services\NominatimGeocoder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee, Dec 2026: coaches zoom out and move their photo so heads aren't cut off, on Find a Coach
 * and on their profile page.
 */
class CoachPhotoFramingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Storage::fake('public');
        $this->mock(NominatimGeocoder::class, fn ($mock) => $mock->shouldReceive('geocode')->andReturn(null));
        Location::query()->create([
            'name' => 'Sommers Bend', 'slug' => 'sommers-bend', 'area' => 'Temecula, CA', 'distance_miles' => 1, 'status' => 'live',
            'latitude' => 33.4936, 'longitude' => -117.1484,
        ]);
    }

    private function coach(string $name = 'Coach Gabe'): Coach
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(5).'@example.test', 'password' => 'password',
            'role' => User::ROLE_COACH, 'phone' => '(951) 555-0199', 'email_verified_at' => now(),
        ])->save();

        $coach = new Coach;
        $coach->forceFill([
            'user_id' => $user->id, 'display_name' => $name, 'slug' => Str::slug($name), 'status' => 'active', 'plan' => 'founding',
            'rate' => 60, 'sport' => 'Soccer', 'specialty' => Coach::SPECIALTIES[0], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'ages' => 'All ages',
        ])->save();
        $coach->towns()->sync([Town::query()->where('name', 'Temecula')->value('id')]);

        return $coach;
    }

    /** @return array<string, mixed> */
    private function profile(Coach $coach, array $extra = []): array
    {
        return $extra + [
            'display_name' => $coach->display_name, 'phone' => '(951) 555-0123', 'sports' => [User::SPORTS[0]],
            'specialties' => [Coach::SPECIALTIES[0]], 'experience' => Coach::EXPERIENCE_OPTIONS[0], 'ages' => 'All ages', 'rate' => 60,
            'towns' => [Town::query()->where('name', 'Temecula')->value('id')],
        ];
    }

    public function test_a_coach_uploads_a_tall_photo_zooms_out_and_moves_it(): void
    {
        $coach = $this->coach();

        $this->actingAs($coach->user)->put('/coach/profile', $this->profile($coach, [
            'photo' => UploadedFile::fake()->image('gabe.jpg', 854, 1211),
            'photo_zoom' => '0.62', 'photo_focus_x' => '50', 'photo_focus_y' => '8.5',
        ]))->assertSessionHasNoErrors();

        $coach->refresh();
        Storage::disk('public')->assertExists($coach->photo_path);
        $this->assertSame([854, 1211], [$coach->photo_width, $coach->photo_height], 'Measured from the saved file.');
        $this->assertSame(['url' => $coach->photoUrl(), 'ratio' => 0.7052, 'zoom' => 0.62, 'x' => 50.0, 'y' => 8.5], $coach->photoFrame());

        $style = 'style="--photo-ratio: 0.7052; --photo-zoom: 0.62; --photo-x: 0.5; --photo-y: 0.085;"';
        auth()->logout();
        $find = $this->get('/find-a-coach')->assertOk()->getContent();
        $this->assertStringContainsString($style, $find, 'Find a Coach uses the coach\'s framing.');
        $this->assertStringContainsString($style, $this->get('/coaches/coach-gabe')->assertOk()->getContent(), 'So does the profile page.');
        $this->assertStringContainsString('coach-photo.css', $find);
    }

    /**
     * Lee, Dec 9: the home page cards still cut heads off, and the preview didn't match what families saw
     * on wider phones. Every public photo is now one portrait shape, the same as the coach's preview.
     */
    public function test_home_page_find_a_coach_and_profile_all_show_the_previewed_portrait(): void
    {
        $coach = $this->coach();
        $this->actingAs($coach->user)->put('/coach/profile', $this->profile($coach, [
            'photo' => UploadedFile::fake()->image('lee.png', 1254, 1254),
            'photo_zoom' => '1.1', 'photo_focus_x' => '45', 'photo_focus_y' => '5',
        ]))->assertSessionHasNoErrors();
        auth()->logout();

        $style = 'style="--photo-ratio: 1; --photo-zoom: 1.1; --photo-x: 0.45; --photo-y: 0.05;"';
        $portrait = 'class="coach-photo-frame coach-photo-frame--portrait';

        $home = $this->get('/')->assertOk();
        $temecula = collect($home->viewData('homeTowns'))->firstWhere('name', 'Temecula');
        $card = collect($temecula['coaches'])->firstWhere('name', 'Coach Gabe');
        $this->assertStringContainsString($portrait, $card['photoHtml'], 'Home page town cards use the coach photo frame.');
        $this->assertStringContainsString($style, $card['photoHtml'], 'With the coach’s saved zoom and position.');
        $this->assertStringContainsString('coach.photoHtml', file_get_contents(public_path('assets/js/index.js')));

        foreach (['/find-a-coach', '/coaches/coach-gabe'] as $url) {
            $html = $this->get($url)->assertOk()->getContent();
            $this->assertStringContainsString($portrait, $html, $url.' uses the same portrait shape.');
            $this->assertStringContainsString($style, $html, $url.' uses the saved framing.');
        }

        $css = file_get_contents(public_path('assets/css/coach-photo.css'));
        $this->assertMatchesRegularExpression('/\.coach-photo-frame--portrait\s*\{[^}]*aspect-ratio:\s*4\s*\/\s*5/', $css, 'One fixed shape at every screen size.');
    }

    public function test_the_profile_page_previews_exactly_what_families_see(): void
    {
        $coach = $this->coach();
        $coach->forceFill(['photo_path' => UploadedFile::fake()->image('p.jpg', 600, 900)->store('coach-photos', 'public')])->save();

        $html = $this->actingAs($coach->user)->get('/coach/profile')->assertOk()->getContent();

        $this->assertStringContainsString('Adjust how your photo looks', $html);
        $this->assertStringContainsString('data-photo-zoom', $html);
        $this->assertStringContainsString('>Home page, Find a Coach and your profile page, on phones and computers</figcaption>', $html);
        $this->assertStringContainsString('>Booking page</figcaption>', $html);
        $this->assertStringContainsString('class="coach-photo-frame coach-photo-frame--portrait coach-photo-adjust__frame"', $html, 'Same shape as the public pages.');
        $this->assertStringNotContainsString('On phones (Find a Coach and profile)', $html);
        $this->assertStringContainsString('name="photo_focus_y" value="25"', $html, 'Starts leaning up, where faces usually are.');
        $this->assertStringContainsString('coach-photo-adjust.js', $html);
    }

    public function test_framing_values_are_checked(): void
    {
        $coach = $this->coach();

        $this->actingAs($coach->user)->put('/coach/profile', $this->profile($coach, ['photo_zoom' => '9', 'photo_focus_y' => '140']))
            ->assertSessionHasErrors(['photo_zoom', 'photo_focus_y']);
    }

    public function test_saving_without_framing_keeps_it_and_removing_the_photo_clears_it(): void
    {
        $coach = $this->coach();
        $this->actingAs($coach->user)->put('/coach/profile', $this->profile($coach, [
            'photo' => UploadedFile::fake()->image('p.jpg', 800, 1200), 'photo_zoom' => '0.8', 'photo_focus_x' => '40', 'photo_focus_y' => '10',
        ]));
        $path = $coach->fresh()->photo_path;

        $this->put('/coach/profile', $this->profile($coach))->assertSessionHasNoErrors();
        $this->assertSame(0.8, $coach->fresh()->photo_zoom);

        $this->put('/coach/profile', $this->profile($coach, ['remove_photo' => '1']))->assertSessionHasNoErrors();
        $coach->refresh();
        $this->assertNull($coach->photo_path);
        $this->assertNull($coach->photo_zoom);
        $this->assertNull($coach->photo_width);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_older_photos_are_measured_once_and_framed_leaning_up(): void
    {
        $coach = $this->coach();
        $coach->forceFill(['photo_path' => UploadedFile::fake()->image('old.jpg', 1254, 1254)->store('coach-photos', 'public')])->save();
        $updatedAt = $coach->fresh()->updated_at;

        $this->get('/find-a-coach')->assertOk()->assertSee('--photo-ratio: 1; --photo-zoom: 1; --photo-x: 0.5; --photo-y: 0.25;', false);

        $coach->refresh();
        $this->assertSame([1254, 1254], [$coach->photo_width, $coach->photo_height]);
        $this->assertEquals($updatedAt, $coach->updated_at, 'Measuring doesn\'t count as an edit.');
    }

    public function test_booking_pages_show_the_framed_photo_in_the_small_circle(): void
    {
        $coach = $this->coach();
        $parent = new User;
        $parent->forceFill(['name' => 'Parent', 'email' => 'parent@example.test', 'password' => 'password', 'role' => User::ROLE_ATHLETE, 'phone' => '(951) 555-0101', 'email_verified_at' => now()])->save();

        $this->actingAs($parent)->get('/book/coach-gabe')->assertOk()
            ->assertSee('class="coach-photo-frame book-coach-chip__photo"', false);
    }
}
