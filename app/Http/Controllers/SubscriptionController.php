<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\StripeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Stripe\Exception\ApiErrorException;

/**
 * Parent "Family membership" ($10/mo): books Open Group Sessions, coach reports, text alerts.
 */
class SubscriptionController extends Controller
{
    public function checkout(Request $request, StripeService $stripe): RedirectResponse
    {
        $user = $this->parent($request);
        // Where to land afterwards, e.g. the group session they were booking.
        $returnTo = $this->returnPath($request->input('return_to'));
        $request->session()->put('membership.return_to', $returnTo);

        if ($user->isOnlyOnFreeTrial()) {
            return redirect($returnTo ?? route('player-dashboard'))->with('success', 'You’re on your free trial, so every member feature is already on. Nothing to pay until it ends on '.$user->trial_ends_at->format('M j, Y').'.');
        }

        if ($user->hasActiveSubscription()) {
            return redirect($returnTo ?? route('player-dashboard'))->with('success', 'Your Family membership is already active.');
        }

        // Sample mode only: activate a one-month membership so flows can be tested. Anything
        // else without Stripe is a setup problem and must never give a membership away.
        if (! $stripe->enabled() && ! $stripe->sampleMode()) {
            return redirect()->route('player-dashboard')->with('error', 'Membership checkout isn’t available right now. Please try again shortly.');
        }

        if ($stripe->sampleMode()) {
            $user->forceFill([
                'subscription_status' => 'active',
                'subscription_ends_at' => now()->addMonth(),
                'subscription_cancel_at_period_end' => false,
            ])->save();

            $request->session()->forget('membership.return_to');

            return redirect($returnTo ?? route('player-dashboard'))->with('success', 'Family membership activated (sample mode — no charge).');
        }

        try {
            $session = $stripe->createSubscriptionCheckout(
                $user,
                route('subscription.return', absolute: true).'?session_id={CHECKOUT_SESSION_ID}',
                $returnTo ? url($returnTo) : route('player-dashboard', absolute: true).'#membership'
            );
        } catch (ApiErrorException $e) {
            report($e);

            return redirect()->route('player-dashboard')->with('error', 'Could not start checkout: '.$e->getMessage());
        }

        return redirect()->away($session->url);
    }

    public function returnFromCheckout(Request $request, StripeService $stripe): RedirectResponse
    {
        $user = $this->parent($request);
        $sessionId = (string) $request->query('session_id', '');

        if ($stripe->enabled() && $sessionId !== '') {
            try {
                $stripe->syncSubscriptionFromCheckout($user, $sessionId);
            } catch (ApiErrorException $e) {
                report($e);
            }
        }

        $returnTo = $this->returnPath($request->session()->pull('membership.return_to'));

        return redirect($returnTo ?? route('player-dashboard'))->with(
            'success',
            $user->fresh()->hasActiveSubscription()
                ? 'Welcome to the Family membership. Open Group Sessions, coach reports and text alerts are on.'
                : 'Payment received. Your membership will show as active in a moment.'
        );
    }

    /**
     * Cancel at the end of the paid period (benefits stay until then), or undo that.
     */
    public function update(Request $request, StripeService $stripe): RedirectResponse
    {
        $user = $this->parent($request);
        $cancel = $request->boolean('cancel');

        if ($user->isComplimentaryMember()) {
            return back()->with('success', 'Your membership is complimentary, so there’s nothing to cancel or pay.');
        }

        if ($user->isOnlyOnFreeTrial()) {
            return back()->with('success', 'You’re on the free trial, so there’s nothing to cancel or pay.');
        }

        if ($stripe->enabled() && filled($user->stripe_subscription_id)) {
            try {
                $stripe->setSubscriptionCancelAtPeriodEnd($user, $cancel);
            } catch (ApiErrorException $e) {
                report($e);

                return back()->with('error', 'Could not update your membership: '.$e->getMessage());
            }
        } else {
            $user->forceFill(['subscription_cancel_at_period_end' => $cancel])->save();
        }

        $endsAt = $user->fresh()->subscription_ends_at?->format('M j, Y');

        return back()->with('success', $cancel
            ? 'Membership cancelled. Your benefits continue until '.($endsAt ?? 'the end of this period').'.'
            : 'Membership renewed — it will continue automatically.');
    }

    /** A path on this site ("/book/lee?group=3"), never another site. */
    private function returnPath(mixed $path): ?string
    {
        $path = is_string($path) ? trim($path) : '';
        $unsafe = str_starts_with($path, '//') || str_contains($path, '\\') || strpbrk($path, "\r\n") !== false;

        if ($path === '' || strlen($path) > 500 || ! str_starts_with($path, '/') || $unsafe) {
            return null;
        }

        return $path;
    }

    private function parent(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User && $user->isAthlete(), 403);

        return $user;
    }
}
