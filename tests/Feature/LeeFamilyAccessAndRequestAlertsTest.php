<?php

namespace Tests\Feature;

use App\Mail\BookingConfirmedMail;
use App\Mail\SessionRequestForCoachMail;
use App\Models\Booking;
use App\Models\Coach;
use App\Models\CoachGroupSession;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\TextMessage;
use App\Models\Town;
use App\Models\User;
use App\Services\StripeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee's December 9 list: one card for brothers and sisters on the same group session,
 * complimentary memberships, Open Group Sessions for members, Request a Session for everyone,
 * coach alerts for new requests, and no more $2 booking fee.
 */
class LeeFamilyAccessAndRequestAlertsTest extends TestCase
{
    use RefreshDatabase;

    private const TUESDAY = '2026-12-08';

    private Location $park;

    private Town $temecula;

    private Town $murrieta;

    private Coach $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', config('app.timezone')));
        // The booking fee is left at the site's own setting: these tests check it is off.
        config([
            'coachnow.subscription.gate_features' => true,
            'coachnow.subscription.price' => 10,
            'coachnow.payments.sample_mode' => true,
            'coachnow.payments.fee_waived_until' => null,
            'coachnow.sms.driver' => 'log',
            'coachnow.sms.coaches' => false,
        ]);
        $this->app->instance(StripeService::class, new FakeStripe);

        // The towns migration already adds Lee's eight towns.
        $this->temecula = Town::query()->firstOrCreate(['slug' => 'temecula'], ['name' => 'Temecula', 'sort_order' => 1]);
        $this->murrieta = Town::query()->firstOrCreate(['slug' => 'murrieta'], ['name' => 'Murrieta', 'sort_order' => 2]);
        $this->park = Location::query()->create(['name' => 'Crown Valley', 'slug' => 'crown-valley', 'area' => 'Temecula', 'distance_miles' => 1, 'status' => 'live']);

        $this->coach = $this->makeCoach('Coach Lee', 'lee', ['Soccer', 'Futsal'], [$this->temecula, $this->murrieta]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  list<string>  $sports  @param  list<Town>  $towns */
    private function makeCoach(string $name, string $slug, array $sports, array $towns, string $status = 'active', bool $optIn = false): Coach
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => $slug.'@example.test', 'password' => 'password', 'role' => 'coach',
            'phone' => '(951) 555-0199', 'sms_opt_in' => $optIn, 'email_verified_at' => now(),
        ])->save();

        $coach = new Coach;
        $coach->forceFill([
            'user_id' => $user->id, 'location_id' => $this->park->id, 'display_name' => $name, 'slug' => $slug,
            'status' => $status, 'plan' => 'founding', 'rate' => 60, 'group_rate' => 30, 'max_group_size' => 6,
            'sports' => $sports, 'sport' => $sports[0] ?? null, 'payment_instructions' => 'Venmo @'.$slug,
        ])->save();
        $coach->towns()->sync(collect($towns)->pluck('id')->all());

        return $coach->fresh(['towns', 'user', 'location']);
    }

    private function family(string $name, bool $member = false, bool $complimentary = false): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(5).'@example.test', 'password' => 'password', 'role' => 'athlete',
            'phone' => '(951) 555-0100', 'email_verified_at' => now(),
            'subscription_status' => $member ? 'active' : null, 'subscription_ends_at' => $member ? now()->addMonth() : null,
            'membership_complimentary' => $complimentary,
        ])->save();

        return $user;
    }

    private function group(array $overrides = []): CoachGroupSession
    {
        $group = CoachGroupSession::query()->create(array_merge([
            'coach_id' => $this->coach->id, 'location_id' => $this->park->id, 'session_type' => 'Group Training', 'sport' => 'Soccer',
            'session_date' => self::TUESDAY, 'session_time' => '16:00', 'duration_minutes' => 60, 'max_players' => 6,
            'status' => 'open', 'is_public' => true, 'price_per_player' => 30,
        ], $overrides));
        $group->ensureShareToken();

        return $group;
    }

    private function booking(User $account, string $player, ?CoachGroupSession $group = null, float $amount = 30, string $date = self::TUESDAY): Booking
    {
        return Booking::query()->create([
            'reference' => 'CN-'.random_int(1000, 9999).Str::random(3),
            'coach_id' => $this->coach->id, 'athlete_id' => $account->id, 'location_id' => $this->park->id,
            'athlete_name' => $player, 'session_type' => $group?->session_type ?? 'Private 1-on-1',
            'session_date' => $date, 'session_time' => '16:00:00', 'duration_minutes' => 60,
            'amount' => $amount, 'coach_payout_amount' => $amount, 'payment_status' => Booking::PAID_DIRECTLY,
            'status' => 'confirmed', 'max_players' => $group ? 6 : null, 'group_session_id' => $group?->id,
        ]);
    }

    private function postRequest(User $parent, array $overrides = []): SessionRequest
    {
        $response = $this->actingAs($parent)->postJson('/api/session-requests', $overrides + [
            'location_id' => 'crown-valley',
            'location_name' => 'Crown Valley',
            'session_date' => '2026-12-15',
            'session_time' => '4:00 PM',
            'session_type' => 'Small Group Training',
            'sport' => 'Soccer',
        ])->assertCreated();

        return SessionRequest::query()->where('reference', $response->json('data.id'))->firstOrFail();
    }

    // —— 1. One card for brothers and sisters on the same group session ——

    public function test_two_children_on_one_group_session_share_one_card(): void
    {
        $parent = $this->family('Beckam Underwood', member: true);
        $group = $this->group();
        $beckam = $this->booking($parent, 'Beckam', $group);
        $arianna = $this->booking($parent, 'Arianna', $group);
        $this->booking($parent, 'Beckam', null, 60, '2026-12-10');

        $html = $this->actingAs($parent)->get('/player-dashboard')->assertOk()->getContent();

        $this->assertSame(1, substr_count($html, 'data-family-card'), 'One card for the group session.');
        $this->assertSame(2, substr_count($html, 'data-booking-card'), 'The family card plus the private session.');
        $this->assertStringContainsString('Group Training', $html);
        $this->assertStringContainsString('Beckam and Arianna', $html);
        $this->assertStringContainsString('$30 per player', $html);
        $this->assertMatchesRegularExpression('/Total to pay your coach<\/dt><dd data-family-total>\$60</', $html);
        $this->assertStringContainsString('Coach Lee', $html);
        $this->assertStringContainsString('Crown Valley', $html);
        // Each child can still be cancelled on their own.
        $this->assertStringContainsString('data-reference="'.$beckam->reference.'"', $html);
        $this->assertStringContainsString('data-reference="'.$arianna->reference.'"', $html);
        $this->assertStringContainsString('>Cancel Arianna</button>', $html);
    }

    public function test_cancelling_one_child_keeps_the_other_booked(): void
    {
        $parent = $this->family('Beckam Underwood', member: true);
        $group = $this->group();
        $beckam = $this->booking($parent, 'Beckam', $group);
        $arianna = $this->booking($parent, 'Arianna', $group);

        $this->actingAs($parent)->postJson("/api/bookings/{$arianna->reference}/cancel")->assertOk();

        $this->assertSame('cancelled', $arianna->fresh()->status);
        $this->assertSame('confirmed', $beckam->fresh()->status);

        $html = $this->get('/player-dashboard')->assertOk()->getContent();
        $this->assertStringNotContainsString('data-family-card', $html, 'Only Beckam is left, so a normal card.');
        $this->assertStringContainsString('data-reference="'.$beckam->reference.'"', $html);
    }

    public function test_sessions_with_different_prices_list_each_child(): void
    {
        $parent = $this->family('Beckam Underwood', member: true);
        $group = $this->group();
        $this->booking($parent, 'Beckam', $group, 60);
        $this->booking($parent, 'Arianna', $group, 30);

        $this->actingAs($parent)->get('/player-dashboard')->assertOk()
            ->assertSee('Beckam $60 · Arianna $30')
            ->assertSee('data-family-total>$90', false);
    }

    // —— 2. Complimentary membership ——

    public function test_a_complimentary_member_has_every_member_feature_and_nothing_to_pay(): void
    {
        $kid = $this->family('Arianna Underwood', complimentary: true);
        // An old sample membership that ran out must not matter.
        $kid->forceFill(['subscription_status' => 'active', 'subscription_ends_at' => now()->subDays(3)])->save();
        $kid = $kid->fresh();

        $this->assertTrue($kid->hasActiveSubscription());
        $this->assertTrue($kid->hasMemberAccess());
        $this->assertTrue($kid->canGetTextAlerts());

        Carbon::setTestNow(now()->addYears(3));
        $this->assertTrue($kid->fresh()->hasActiveSubscription(), 'It never runs out.');
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', config('app.timezone')));

        $this->actingAs($kid)->get('/player-dashboard')->assertOk()
            ->assertSee('data-membership-complimentary', false)
            ->assertSee('Complimentary membership')
            ->assertDontSee('Cancel membership')
            ->assertDontSee('Become a member');

        $this->post('/membership', ['cancel' => 1])->assertRedirect()->assertSessionHas('success');
        $this->assertTrue($kid->fresh()->hasActiveSubscription());
        $this->assertFalse((bool) $kid->fresh()->subscription_cancel_at_period_end);

        $this->post('/membership/checkout')->assertRedirect(route('player-dashboard'));
        $this->assertTrue($kid->fresh()->membership_complimentary);
    }

    public function test_admin_turns_complimentary_membership_on_and_off(): void
    {
        $kid = $this->family('Beckam Underwood');
        $admin = new User;
        $admin->forceFill(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => 'password', 'role' => 'admin', 'email_verified_at' => now()])->save();

        $this->actingAs($admin)->get('/admin/athletes')->assertOk()->assertSee('Make complimentary')->assertSee('Not a member');

        $this->post("/admin/athletes/{$kid->id}/complimentary", ['complimentary' => 1])->assertRedirect()->assertSessionHas('success');
        $this->assertTrue($kid->fresh()->isComplimentaryMember());
        $this->get('/admin/athletes')->assertOk()->assertSee('Complimentary')->assertSee('End complimentary');

        $this->post("/admin/athletes/{$kid->id}/complimentary", ['complimentary' => 0])->assertRedirect();
        $this->assertFalse($kid->fresh()->hasActiveSubscription());

        // Parents and coaches can't give it to themselves.
        $this->actingAs($kid)->post("/admin/athletes/{$kid->id}/complimentary", ['complimentary' => 1]);
        $this->assertFalse($kid->fresh()->isComplimentaryMember());
    }

    // —— 3. Open Group Sessions for members, Request a Session for everyone ——

    public function test_only_members_can_book_an_open_group_session(): void
    {
        $group = $this->group();
        $nonmember = $this->family('Nora Nonmember');

        $this->actingAs($nonmember)->postJson("/api/group-sessions/{$group->id}/join", ['players' => ['Nora']])
            ->assertForbidden()
            ->assertJsonPath('membership_required', true)
            ->assertJsonPath('message', 'Open Group Sessions are for Family members. Become a member for $10 per month to book.');
        $this->assertSame(0, Booking::query()->count());

        $this->actingAs($this->family('Mia Member', member: true))->postJson("/api/group-sessions/{$group->id}/join", ['players' => ['Mia']])->assertCreated();
        $this->actingAs($this->family('Arianna Underwood', complimentary: true))->postJson("/api/group-sessions/{$group->id}/join", ['players' => ['Arianna']])->assertCreated();
        $this->assertSame(2, Booking::query()->count());
    }

    public function test_everyone_can_browse_open_groups_and_non_members_are_asked_to_join_on_book_now(): void
    {
        $group = $this->group();

        // Guests browse and sign in to book.
        $guest = $this->get('/training-near-you')->assertOk()->getContent();
        $this->assertStringContainsString('Open Group Sessions', $guest);
        $this->assertStringContainsString('Book Now', $guest);
        $this->assertStringNotContainsString('data-member-prompt', $guest);

        $nonmember = $this->family('Nora Nonmember');
        $page = $this->actingAs($nonmember)->get('/training-near-you')->assertOk()->getContent();
        $this->assertMatchesRegularExpression('/data-member-only\s*>Book Now/', $page);
        $this->assertStringContainsString('Become a member to book', $page);
        $this->assertStringContainsString('$10 per month', $page);
        $this->assertStringContainsString('name="return_to"', $page);

        // From the Book Now link (or after signing in) the booking page asks straight away.
        $this->get('/book/lee?group='.$group->id)->assertOk()->assertSee('data-member-prompt-auto', false)->assertSee('data-member=""', false);
        $this->get($group->shareUrl())->assertOk()->assertSee('data-member-only', false);

        $member = $this->family('Mia Member', member: true);
        $this->actingAs($member)->get('/training-near-you')->assertOk()->assertDontSee('data-member-only', false)->assertDontSee('data-member-prompt', false);
        $this->get('/book/lee?group='.$group->id)->assertOk()->assertDontSee('data-member-prompt-auto', false)->assertSee('data-member="1"', false);
    }

    public function test_after_joining_the_family_comes_back_to_the_group_they_were_booking(): void
    {
        $group = $this->group();
        $nonmember = $this->family('Nora Nonmember');
        $back = '/book/lee?group='.$group->id;

        $this->actingAs($nonmember)->post('/membership/checkout', ['return_to' => $back])->assertRedirect($back);
        $this->assertTrue($nonmember->fresh()->hasActiveSubscription());

        // Never to another site.
        $other = $this->family('Olly Other');
        $this->actingAs($other)->post('/membership/checkout', ['return_to' => '//evil.example/x'])->assertRedirect(route('player-dashboard'));
        $this->actingAs($this->family('Pat Parent'))->post('/membership/checkout', ['return_to' => 'https://evil.example/x'])->assertRedirect(route('player-dashboard'));
    }

    public function test_request_a_session_is_open_to_non_members(): void
    {
        $nonmember = $this->family('Nora Nonmember');

        $this->actingAs($nonmember)->get('/request-a-coach')->assertOk()->assertDontSee('part of the Family Membership');
        $request = $this->postRequest($nonmember);
        $this->assertSame('open', $request->status);

        $this->actingAs($nonmember)->get('/player-dashboard')->assertOk()
            ->assertSee('Book Open Group Sessions near you')
            ->assertSee('Booking a coach, requesting a coach and joining requested sessions are free for everyone.');
    }

    // —— 4. New requests reach the right coaches ——

    public function test_a_soccer_request_in_temecula_emails_every_soccer_coach_in_temecula(): void
    {
        $futsalOnly = $this->makeCoach('Fay Futsal', 'fay', ['Futsal'], [$this->temecula]);
        $murrietaOnly = $this->makeCoach('Mo Murrieta', 'mo', ['Soccer'], [$this->murrieta]);
        $paused = $this->makeCoach('Pia Paused', 'pia', ['Soccer'], [$this->temecula], 'paused');
        $pending = $this->makeCoach('Pete Pending', 'pete', ['Soccer'], [$this->temecula], 'pending');
        $another = $this->makeCoach('Sam Soccer', 'sam', ['Soccer', 'Gym / Personal Training'], [$this->temecula]);

        $request = $this->postRequest($this->family('Beckam Underwood', complimentary: true));

        Mail::assertSent(SessionRequestForCoachMail::class, 2);
        foreach ([$this->coach, $another] as $coach) {
            Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($coach->user->email));
        }
        foreach ([$futsalOnly, $murrietaOnly, $paused, $pending] as $coach) {
            Mail::assertNotSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($coach->user->email));
        }

        $mail = Mail::sent(SessionRequestForCoachMail::class, fn ($m) => $m->hasTo('lee@example.test'))->first();
        $html = $mail->render();
        $this->assertSame('New Soccer coach request: Tue, Dec 15 · 4:00 PM', $mail->envelope()->subject);
        $this->assertStringContainsString('Small Group Training', $html);
        $this->assertStringContainsString('Tue, Dec 15 · 4:00 PM', $html);
        $this->assertStringContainsString('Crown Valley · Temecula', $html);
        $this->assertStringContainsString('View and accept the request', $html);
        $this->assertStringContainsString('requests=open&amp;request='.$request->reference, $html);
        $this->assertStringContainsString('you coach Soccer in Temecula', $html);
        $this->assertStringNotContainsString('555-0100', $html, 'The family’s phone is shared only after a coach accepts.');
    }

    public function test_an_address_or_another_town_finds_the_right_coaches(): void
    {
        $murrietaCoach = $this->makeCoach('Mo Murrieta', 'mo', ['Soccer'], [$this->murrieta]);
        $parent = $this->family('Pat Parent');

        $this->postRequest($parent, ['location_id' => null, 'location_name' => 'Town Square Park', 'location_city' => '28300 Klickitat St, Murrieta, CA 92563']);

        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($murrietaCoach->user->email));
        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo('lee@example.test'), 'Lee covers Murrieta too.');
        Mail::assertSent(SessionRequestForCoachMail::class, 2);
    }

    public function test_a_request_sent_to_one_coach_only_goes_to_that_coach_and_each_alert_goes_once(): void
    {
        $other = $this->makeCoach('Sam Soccer', 'sam', ['Soccer'], [$this->temecula]);
        $parent = $this->family('Pat Parent');

        $this->postRequest($parent, ['requested_coach_ids' => [$other->id]]);
        Mail::assertSent(SessionRequestForCoachMail::class, 1);
        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo('sam@example.test') && str_contains($mail->render(), 'sent this request to you'));

        // A second request in the same test run must not resend the first one's alerts.
        $this->postRequest($parent, ['session_date' => '2026-12-16']);
        Mail::assertSent(SessionRequestForCoachMail::class, 3);
    }

    public function test_coaches_who_turned_texts_on_also_get_a_text(): void
    {
        config(['coachnow.sms.coaches' => true]);
        $texted = $this->makeCoach('Tia Texts', 'tia', ['Soccer'], [$this->temecula], optIn: true);

        $request = $this->postRequest($this->family('Pat Parent'));

        $text = TextMessage::query()->where('user_id', $texted->user_id)->sole();
        $this->assertSame('coach_new_request', $text->kind);
        // Texts swap "·" for "-" so they stay plain text.
        $this->assertStringContainsString('New Soccer coach request - Small Group Training, Tue, Dec 15 - 4:00 PM at Crown Valley - Temecula', $text->body);
        $this->assertStringContainsString('request='.$request->reference, $text->body);
        $this->assertSame(0, TextMessage::query()->where('user_id', $this->coach->user_id)->count(), 'Lee hasn’t turned texts on.');
    }

    // —— 5. No more $2 booking fee ——

    public function test_the_booking_fee_is_gone_from_booking_checkout_and_membership(): void
    {
        $this->assertSame(0.0, User::bookingFee());
        $nonmember = $this->family('Nora Nonmember');
        $this->coach->availabilitySlots()->create(['location_id' => $this->park->id, 'day_of_week' => 2, 'start_time' => '16:00', 'end_time' => '19:00', 'duration_minutes' => 60]);

        $book = $this->actingAs($nonmember)->get('/book/lee')->assertOk()->getContent();
        $this->assertStringContainsString('data-convenience-fee="0"', $book);
        foreach (['CoachNear fee', 'booking fee', 'stripe-checkout.js', 'bookPayPanel', '$2'] as $gone) {
            $this->assertStringNotContainsString($gone, $book);
        }

        $this->postJson('/api/bookings', ['coach' => 'lee', 'date' => '2026-12-15', 'time' => '16:00', 'location_id' => $this->park->id])
            ->assertCreated()->assertJsonPath('data.convenience_fee', 0)->assertJsonPath('data.due_to_coach', 60);
        $booking = Booking::query()->sole();
        $this->assertNull($booking->fee_status);
        $this->assertEquals(0, $booking->platform_fee_amount);
        Mail::assertSent(BookingConfirmedMail::class, fn ($m) => $m->hasTo($nonmember->email) && ! str_contains($m->render(), 'CoachNear fee'));

        $dashboard = $this->get('/player-dashboard')->assertOk()->getContent();
        $this->assertStringNotContainsString('booking fee', strtolower($dashboard));
        $this->assertStringNotContainsString('$2 ', $dashboard);

        $faq = $this->get('/faq')->assertOk()->getContent();
        $this->assertStringContainsString('CoachNear doesn’t add a booking fee.', $faq);
        $this->assertStringNotContainsString('$2', $faq);
        $this->assertStringNotContainsString('CoachNear fee', $faq);

        $this->get($this->group()->shareUrl())->assertOk()->assertDontSee('CoachNear fee');
    }
}
