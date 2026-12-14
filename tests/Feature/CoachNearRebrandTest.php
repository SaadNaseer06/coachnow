<?php

namespace Tests\Feature;

use App\Mail\WelcomeUserMail;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Lee's rebrand (Dec 2026): CoachNow becomes CoachNear with the same design, and the site moves to
 * coach-near.com. Old addresses redirect page visits; posts (Stripe's webhook) are still handled.
 */
class CoachNearRebrandTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_pages_say_coachnear_and_never_coachnow(): void
    {
        foreach (['home', 'find-a-coach', 'training-near-you', 'about', 'faq', 'contact', 'login', 'register'] as $route) {
            $html = $this->get(route($route))->assertOk()->getContent();
            // Script blocks hold internal code names (window.CoachNowDialog …) that visitors never see.
            $visible = preg_replace('#<script\b[^>]*>.*?</script>#is', '', $html);

            $this->assertStringContainsString('CoachNear', $visible, "The {$route} page shows the new name.");
            $this->assertDoesNotMatchRegularExpression('/\bCoachNow\b|\bCOACHNOW\b/', $visible, "The {$route} page has no old name left.");
        }

        $home = $this->get('/')->getContent();
        $this->assertStringContainsString('alt="CoachNear Logo"', $home);
        // The logo kept its file name, so its address carries a version: browsers that cached the
        // old CoachNow logo fetch the new one instead of showing the old one.
        $this->assertMatchesRegularExpression('#assets/logo\.png\?v=\d+#', $home);
    }

    public function test_emails_carry_the_new_name(): void
    {
        $user = User::factory()->create(['role' => User::ROLE_ATHLETE]);
        $mail = new WelcomeUserMail($user);

        $this->assertSame('Welcome to CoachNear', $mail->envelope()->subject);
        $this->assertDoesNotMatchRegularExpression('/\bCoachNow\b/', $mail->render());
    }

    public function test_old_addresses_redirect_page_visits_to_coach_near_com(): void
    {
        config([
            'coachnow.domain.canonical_host' => 'coach-near.com',
            'coachnow.domain.redirect_hosts' => ['coachnow.online', 'www.coachnow.online', 'www.coach-near.com'],
        ]);

        $this->get('http://coachnow.online/find-a-coach?sport=Soccer')
            ->assertStatus(301)
            ->assertRedirect('https://coach-near.com/find-a-coach?sport=Soccer');
        $this->get('https://www.coachnow.online/')->assertRedirect('https://coach-near.com/');
        $this->get('https://www.coach-near.com/about')->assertRedirect('https://coach-near.com/about');

        // The new address itself is served normally.
        $this->get('https://coach-near.com/about')->assertOk();
    }

    public function test_plain_http_on_the_new_address_goes_to_https(): void
    {
        config([
            'coachnow.domain.canonical_host' => 'coach-near.com',
            'coachnow.domain.redirect_hosts' => ['coachnow.online'],
        ]);

        $this->get('http://coach-near.com/training-near-you?type=camp')
            ->assertStatus(301)
            ->assertRedirect('https://coach-near.com/training-near-you?type=camp');
        $this->get('https://coach-near.com/faq')->assertOk();

        // If the server ever hides HTTPS from PHP, a request on port 443 still isn't redirected (no loop).
        $request = \Illuminate\Http\Request::create('http://coach-near.com/faq');
        $request->server->set('SERVER_PORT', '443');
        $response = (new \App\Http\Middleware\RedirectToCanonicalHost)->handle($request, fn () => response('served'));
        $this->assertSame('served', $response->getContent());

        // Posts are never redirected.
        $response = $this->postJson('http://coach-near.com/api/stripe/webhook', ['type' => 'ping']);
        $this->assertNotContains($response->getStatusCode(), [301, 302, 307, 308]);
    }

    public function test_posts_to_the_old_address_are_not_redirected(): void
    {
        config([
            'coachnow.domain.canonical_host' => 'coach-near.com',
            'coachnow.domain.redirect_hosts' => ['coachnow.online'],
        ]);

        // Stripe's webhook would treat a redirect as a failed delivery, so it must reach the app.
        $response = $this->postJson('https://coachnow.online/api/stripe/webhook', ['type' => 'ping']);
        $this->assertNotContains($response->getStatusCode(), [301, 302, 307, 308]);
    }

    public function test_no_redirect_until_the_new_address_is_switched_on(): void
    {
        config(['coachnow.domain.canonical_host' => null, 'coachnow.domain.redirect_hosts' => []]);

        $this->get('https://coachnow.online/about')->assertOk();
    }
}
