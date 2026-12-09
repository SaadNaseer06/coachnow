<?php

namespace Tests\Feature;

use App\Mail\RequestedSessionAlertMail;
use App\Mail\SessionRequestAcceptedMail;
use App\Mail\SessionRequestForCoachMail;
use App\Models\Coach;
use App\Models\CoachGroupSession;
use App\Models\Location;
use App\Models\SessionRequest;
use App\Models\SessionRequestPlayer;
use App\Models\Town;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Lee's Request a Coach list: families pick an area and a time window, the coach confirms the
 * field and start time, requested group sessions show (in red) under Open Group Sessions for
 * anyone to join, and members hear first about new ones in their area.
 */
class RequestACoachTest extends TestCase
{
    use RefreshDatabase;

    private Town $temecula;

    private Town $murrieta;

    private Location $park;

    private Coach $coach;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00', config('app.timezone')));
        config([
            'coachnow.subscription.gate_features' => true,
            'coachnow.sms.driver' => 'log',
            'coachnow.sms.coaches' => false,
        ]);

        $this->temecula = Town::query()->firstOrCreate(['slug' => 'temecula'], ['name' => 'Temecula', 'sort_order' => 1]);
        $this->murrieta = Town::query()->firstOrCreate(['slug' => 'murrieta'], ['name' => 'Murrieta', 'sort_order' => 2]);
        $this->park = Location::query()->create(['name' => 'Crown Valley', 'slug' => 'crown-valley', 'area' => 'Temecula', 'distance_miles' => 1, 'status' => 'live']);
        $this->coach = $this->makeCoach('Coach Gabe', 'gabe', [$this->temecula]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param  list<Town>  $towns */
    private function makeCoach(string $name, string $slug, array $towns): Coach
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => $slug.'@example.test', 'password' => 'password', 'role' => 'coach',
            'phone' => '(951) 555-0199', 'email_verified_at' => now(),
        ])->save();

        $coach = new Coach;
        $coach->forceFill([
            'user_id' => $user->id, 'location_id' => $this->park->id, 'display_name' => $name, 'slug' => $slug,
            'status' => 'active', 'plan' => 'founding', 'rate' => 60, 'group_rate' => 30, 'max_group_size' => 8,
            'sports' => ['Soccer'], 'sport' => 'Soccer',
        ])->save();
        $coach->towns()->sync(collect($towns)->pluck('id')->all());

        return $coach->fresh(['towns', 'user', 'location']);
    }

    private function family(string $name, bool $member = false, ?Town $area = null, bool $alerts = true): User
    {
        $user = new User;
        $user->forceFill([
            'name' => $name, 'email' => Str::slug($name).'-'.Str::random(5).'@example.test', 'password' => 'password', 'role' => 'athlete',
            'phone' => '(951) 555-0100', 'email_verified_at' => now(),
            'subscription_status' => $member ? 'active' : null, 'subscription_ends_at' => $member ? now()->addMonth() : null,
            'preferred_town_id' => $area?->id, 'request_alerts' => $alerts,
        ])->save();

        return $user;
    }

    private function requestCoach(User $parent, array $overrides = []): SessionRequest
    {
        $response = $this->actingAs($parent)->postJson('/api/session-requests', $overrides + [
            'town_id' => $this->temecula->id,
            'session_date' => '2026-12-15',
            'time_window' => 'Afternoon',
            'session_time' => '4:00 PM',
            'session_type' => 'Skills Training — Group Session',
            'sport' => 'Soccer',
            'min_players' => 3,
            'max_players' => 6,
        ])->assertCreated();

        return SessionRequest::query()->where('reference', $response->json('data.id'))->firstOrFail();
    }

    private function accept(SessionRequest $request, array $overrides = [])
    {
        return $this->actingAs($this->coach->user)->postJson("/api/session-requests/{$request->reference}/accept", $overrides + [
            'price_per_player' => 25,
            'location_id' => $this->park->id,
            'session_time' => '17:30',
        ]);
    }

    private function join(SessionRequest $request, User $parent)
    {
        return $this->actingAs($parent)->postJson("/api/session-requests/{$request->reference}/join", []);
    }

    // —— 1. Name change ——

    public function test_the_page_is_now_request_a_coach_and_the_old_link_still_works(): void
    {
        $parent = $this->family('Pat Parent');

        $this->get('/request-session?coach=gabe')->assertStatus(301)->assertRedirect('/request-a-coach?coach=gabe');
        $this->actingAs($parent)->get('/request-a-coach')->assertOk()
            ->assertSee('Request a Coach')
            ->assertDontSee('Request a Session');
        $this->get('/')->assertSee('Request a Coach')->assertDontSee('Request Session');
    }

    // —— 2. Areas instead of parks; the coach sets the field and the time ——

    public function test_families_choose_an_area_and_a_time_window_not_a_park(): void
    {
        $parent = $this->family('Pat Parent');

        $this->actingAs($parent)->get('/request-a-coach')->assertOk()
            ->assertSee('Choose Your Preferred Area')
            ->assertSee('data-town-name="Temecula"', false)
            ->assertDontSee('Search parks');

        $request = $this->requestCoach($parent);

        $this->assertSame($this->temecula->id, $request->town_id);
        $this->assertNull($request->location_id);
        $this->assertSame('Afternoon', $request->time_window);
        $this->assertSame('16:00:00', $request->session_time);
        $this->assertSame('Afternoon (12 PM – 7 PM)', $request->timeWindowLabel());
        $this->assertSame($this->temecula->id, $parent->fresh()->preferred_town_id, 'Their first area becomes their alert area.');

        // The Temecula coach is emailed, and told they pick the field.
        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo('gabe@example.test')
            && str_contains($mail->render(), 'Temecula area')
            && str_contains($mail->render(), 'you choose the field'));
    }

    public function test_the_preferred_start_must_be_inside_the_window(): void
    {
        $this->actingAs($this->family('Pat Parent'))->postJson('/api/session-requests', [
            'town_id' => $this->temecula->id, 'session_date' => '2026-12-15', 'time_window' => 'Morning', 'session_time' => '4:00 PM',
            'session_type' => 'Skills Training — Group Session', 'sport' => 'Soccer',
        ])->assertUnprocessable()->assertJsonPath('message', 'Pick a start time inside your morning window.');
    }

    public function test_the_coach_must_set_the_field_and_a_time_inside_the_window(): void
    {
        $request = $this->requestCoach($this->family('Pat Parent'));

        $this->accept($request, ['location_id' => null])->assertUnprocessable()->assertJsonValidationErrors('location_id');
        $this->accept($request, ['session_time' => '20:00'])->assertUnprocessable()
            ->assertJsonPath('message', 'Pick a start time inside the family’s window: Afternoon (12 PM – 7 PM).');
        $this->assertSame('open', $request->fresh()->status);
    }

    public function test_the_coach_can_type_in_a_new_field_and_everyone_on_it_is_told_where_and_when(): void
    {
        $parent = $this->family('Pat Parent');
        $request = $this->requestCoach($parent);
        $joiner = $this->family('Jo Joiner');
        $this->join($request, $joiner)->assertOk();

        $this->accept($request, [
            'location_id' => 'other',
            'new_location_name' => 'Pauba Ranch Field',
            'new_location_address' => '31155 Pauba Rd, Temecula, CA 92592',
        ])->assertOk()->assertJsonPath('data.status', 'awaiting_deposit');

        $request->refresh();
        $field = Location::query()->where('name', 'Pauba Ranch Field')->sole();
        $this->assertSame($this->coach->id, (int) $field->coach_id);
        $this->assertSame($field->id, $request->location_id);
        $this->assertSame('17:30:00', $request->session_time);

        foreach ([$parent, $joiner] as $family) {
            Mail::assertSent(SessionRequestAcceptedMail::class, fn ($mail) => $mail->hasTo($family->email)
                && str_contains($mail->render(), 'Pauba Ranch Field')
                && str_contains($mail->render(), '5:30 PM'));
        }
    }

    // —— 3 & 4. Requested group sessions under Open Group Sessions, in red ——

    public function test_requested_group_sessions_show_under_open_group_sessions_before_a_coach_accepts(): void
    {
        CoachGroupSession::query()->create([
            'coach_id' => $this->coach->id, 'location_id' => $this->park->id, 'session_type' => 'Coach Group', 'sport' => 'Soccer',
            'session_date' => '2026-12-16', 'session_time' => '16:00', 'duration_minutes' => 60, 'max_players' => 6,
            'status' => 'open', 'is_public' => true, 'price_per_player' => 30,
        ]);
        $group = $this->requestCoach($this->family('Pat Parent'));
        // A group request sent to chosen coaches is public too.
        $chosen = $this->requestCoach($this->family('Cam Chosen'), ['requested_coach_ids' => [$this->coach->id], 'session_date' => '2026-12-17']);
        $private = $this->requestCoach($this->family('Ola One'), ['session_type' => 'Private 1-on-1 Session', 'min_players' => null, 'max_players' => 1, 'session_date' => '2026-12-18']);

        $html = $this->get('/training-near-you')->assertOk()->getContent();

        $this->assertStringContainsString('tny-card is-group', $html);
        $this->assertStringContainsString('Open group', $html);
        $this->assertStringContainsString('tny-card is-requested', $html);
        $this->assertStringContainsString('Requested session', $html);
        $this->assertStringContainsString('Coach Needed', $html);
        $this->assertStringContainsString('/requests/'.$group->reference, $html);
        $this->assertStringContainsString('/requests/'.$chosen->reference, $html);
        $this->assertStringNotContainsString('/requests/'.$private->reference, $html);
        $this->assertStringNotContainsString('Open Session Requests', $html, 'One list now, not two.');

        $this->get('/requests/'.$chosen->reference)->assertOk()->assertSee('Requested session');
        // A 1-on-1 sent to a chosen coach stays private.
        $direct = $this->requestCoach($this->family('Dee Direct'), ['session_type' => 'Private 1-on-1 Session', 'min_players' => null, 'max_players' => 1, 'session_date' => '2026-12-19', 'requested_coach_ids' => [$this->coach->id]]);
        $this->get('/requests/'.$direct->reference)->assertNotFound();
    }

    public function test_anyone_can_join_a_requested_session_for_free_even_one_sent_to_chosen_coaches(): void
    {
        $request = $this->requestCoach($this->family('Cam Chosen'), ['requested_coach_ids' => [$this->coach->id]]);
        $nonmember = $this->family('Nora Nonmember');

        $this->join($request, $nonmember)->assertOk();
        $this->assertTrue($request->fresh()->playerFor($nonmember)->isPending());
    }

    public function test_an_accepted_session_below_the_minimum_stays_open_and_red_until_the_coach_closes_it(): void
    {
        $request = $this->requestCoach($this->family('Pat Parent'));
        $this->join($request, $this->family('Jo Joiner'))->assertOk();
        $this->accept($request)->assertOk();

        $request->refresh();
        $this->assertTrue($request->needsMorePlayers());
        $html = $this->get('/training-near-you')->getContent();
        $this->assertStringContainsString('tny-card is-requested', $html);
        $this->assertStringContainsString('More Players Needed', $html);

        // Closing needs the minimum (3) first.
        $patch = fn (bool $closed) => $this->actingAs($this->coach->user)
            ->patchJson("/api/session-requests/{$request->reference}", ['joins_closed' => $closed]);
        $patch(true)->assertUnprocessable()->assertJsonPath('message', 'You can close it to new players once 3 players are on it.');

        $this->join($request, $this->family('Third Family'))->assertOk();
        $this->assertSame('Coach Confirmed', $request->fresh()->publicStatusLabel());
        $this->assertStringContainsString('Coach Confirmed', $this->get('/training-near-you')->getContent(), 'Still listed (and red) while it stays open.');

        $patch(true)->assertOk()->assertJsonPath('data.joins_closed', true);
        $this->assertStringNotContainsString('/requests/'.$request->reference, $this->get('/training-near-you')->getContent());
        $this->join($request, $this->family('Late Family'))->assertUnprocessable()
            ->assertJsonPath('message', 'The coach closed this session to new players.');

        $patch(false)->assertOk()->assertJsonPath('data.joins_closed', false);
    }

    public function test_a_request_close_to_its_start_is_marked_urgent(): void
    {
        $soon = $this->requestCoach($this->family('Pat Parent'), ['session_date' => '2026-12-02']);
        $later = $this->requestCoach($this->family('Lou Later'));

        $this->assertTrue($soon->fresh()->isUrgent());
        $this->assertFalse($later->fresh()->isUrgent());
        $this->assertStringContainsString('Urgent request', $this->get('/training-near-you')->getContent());
    }

    // —— 5. Member alerts ——

    public function test_members_in_the_area_hear_first_about_a_new_requested_group_session(): void
    {
        $member = $this->family('Mia Member', member: true, area: $this->temecula);
        $nonmember = $this->family('Nora Nonmember', area: $this->temecula);
        $optedOut = $this->family('Otto Off', member: true, area: $this->temecula, alerts: false);
        $elsewhere = $this->family('Elle Elsewhere', member: true, area: $this->murrieta);
        $requester = $this->family('Pat Parent', member: true, area: $this->temecula);

        $request = $this->requestCoach($requester);

        Mail::assertSent(RequestedSessionAlertMail::class, 1);
        Mail::assertSent(RequestedSessionAlertMail::class, fn ($mail) => $mail->hasTo($member->email)
            && str_contains($mail->render(), '/requests/'.$request->reference)
            && str_contains($mail->render(), 'Temecula'));
        foreach ([$nonmember, $optedOut, $elsewhere, $requester] as $notTold) {
            Mail::assertNotSent(RequestedSessionAlertMail::class, fn ($mail) => $mail->hasTo($notTold->email));
        }
    }

    public function test_one_on_one_requests_do_not_alert_members(): void
    {
        $this->family('Mia Member', member: true, area: $this->temecula);
        $this->requestCoach($this->family('Pat Parent'), ['session_type' => 'Private 1-on-1 Session', 'min_players' => null, 'max_players' => 1]);

        Mail::assertNotSent(RequestedSessionAlertMail::class);
    }

    public function test_families_choose_their_area_and_members_switch_alerts_on_or_off(): void
    {
        $member = $this->family('Mia Member', member: true);
        $this->actingAs($member)->get('/player-dashboard')->assertOk()
            ->assertSee('Get notified first')
            ->assertSee('Never miss a training opportunity.');

        $this->actingAs($member)->post('/account/request-alerts', ['request_alerts' => 1])
            ->assertSessionHasErrors('preferred_town_id', null, 'requestAlerts');
        $this->actingAs($member)->post('/account/request-alerts', ['preferred_town_id' => $this->murrieta->id, 'request_alerts' => 1])
            ->assertSessionHasNoErrors();
        $this->assertTrue($member->fresh()->getsRequestedSessionAlerts());

        $this->actingAs($member)->post('/account/request-alerts', ['preferred_town_id' => $this->murrieta->id, 'request_alerts' => 0]);
        $this->assertFalse($member->fresh()->getsRequestedSessionAlerts());

        $nonmember = $this->family('Nora Nonmember');
        $this->actingAs($nonmember)->get('/player-dashboard')->assertSee('Become a member to get alerts');
        $this->actingAs($nonmember)->post('/account/request-alerts', ['preferred_town_id' => $this->temecula->id, 'request_alerts' => 1])
            ->assertSessionHasNoErrors();
        $this->assertSame($this->temecula->id, $nonmember->fresh()->preferred_town_id);
        $this->assertFalse($nonmember->fresh()->getsRequestedSessionAlerts(), 'Alerts are a member benefit.');
    }

    // —— 6. Coach alerts ——

    public function test_every_coach_serving_the_area_is_emailed_and_others_are_not(): void
    {
        $alsoTemecula = $this->makeCoach('Coach Lee', 'lee', [$this->temecula, $this->murrieta]);
        $murrietaOnly = $this->makeCoach('Coach Max', 'max', [$this->murrieta]);

        $this->requestCoach($this->family('Pat Parent'));

        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo('gabe@example.test'));
        Mail::assertSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($alsoTemecula->user->email));
        Mail::assertNotSent(SessionRequestForCoachMail::class, fn ($mail) => $mail->hasTo($murrietaOnly->user->email));
    }

    public function test_the_coach_sees_the_window_and_picks_the_field_when_accepting(): void
    {
        $request = $this->requestCoach($this->family('Pat Parent'));
        $portal = $request->fresh()->toPortalArray();

        $this->assertTrue($portal['needs_location']);
        $this->assertSame('Temecula area', $portal['location']);
        $this->assertSame('Afternoon (12 PM – 7 PM)', $portal['time_window_label']);
        $this->assertSame(['value' => '12:00', 'label' => '12:00 PM'], $portal['time_options'][0]);
        $this->assertSame(['value' => '18:45', 'label' => '6:45 PM'], last($portal['time_options']));

        $this->actingAs($this->coach->user)->get('/coach/dashboard')->assertOk()
            ->assertSee('id="coachAcceptLocation"', false)
            ->assertSee('Crown Valley')
            ->assertSee('Other location (type it in)');

        // A family's request is in Training Near You as the request, never twice.
        $this->accept($request)->assertOk();
        $this->assertSame(1, substr_count($this->get('/training-near-you')->getContent(), 'Skills Training — Group Session'));
        $this->assertSame(SessionRequestPlayer::PENDING, $request->fresh()->players->first()->status);
    }
}
