<?php

namespace App\Http\Controllers\Coach;

use App\Http\Controllers\Controller;
use App\Models\Coach;
use App\Services\StripeService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Stripe\Exception\ApiErrorException;

/**
 * Coach plans (Lee, Dec 2026): Standard keeps the profile on Find a Coach; Full Access adds
 * Request a Coach. Founding and complimentary coaches never pay.
 */
class CoachPlanController extends Controller
{
    public function checkout(Request $request, StripeService $stripe): RedirectResponse
    {
        $coach = $this->coach($request);
        $plan = $this->plan($request);

        if ($free = $this->nothingToPay($coach)) {
            return redirect()->route('coach.dashboard')->with('success', $free);
        }

        if ($coach->hasPaidPlan()) {
            return $this->change($request, $stripe);
        }

        // Sample mode only: turn the plan on for a month so flows can be tested. Anything else
        // without Stripe is a setup problem and must never give a plan away.
        if (! $stripe->enabled() && ! $stripe->sampleMode()) {
            return redirect()->route('coach.dashboard')->with('error', 'Plan checkout isn’t available right now. Please try again shortly.');
        }

        if ($stripe->sampleMode()) {
            $coach->forceFill([
                'subscription_plan' => $plan,
                'subscription_status' => 'active',
                'subscription_ends_at' => now()->addMonth(),
                'subscription_cancel_at_period_end' => false,
            ])->save();

            return redirect()->route('coach.dashboard')->with('success', Coach::paidPlanName($plan).' is on (sample mode, no charge).');
        }

        try {
            $session = $stripe->createCoachPlanCheckout(
                $coach,
                $plan,
                route('coach.plan.return', absolute: true).'?session_id={CHECKOUT_SESSION_ID}',
                route('coach.dashboard', absolute: true).'#plan'
            );
        } catch (ApiErrorException $e) {
            report($e);

            return redirect()->route('coach.dashboard')->with('error', 'Could not start checkout: '.$e->getMessage());
        }

        return redirect()->away($session->url);
    }

    public function returnFromCheckout(Request $request, StripeService $stripe): RedirectResponse
    {
        $coach = $this->coach($request);
        $sessionId = (string) $request->query('session_id', '');

        if ($stripe->enabled() && $sessionId !== '') {
            try {
                $stripe->syncCoachPlanFromCheckout($coach, $sessionId);
            } catch (ApiErrorException $e) {
                report($e);
            }
        }

        $coach->refresh();
        if (! $coach->hasPaidPlan()) {
            return redirect()->route('coach.dashboard')->with('success', 'Thanks! Your plan will show here in a moment.');
        }

        $name = Coach::paidPlanName((string) $coach->subscription_plan);

        return redirect()->route('coach.dashboard')->with('success', $coach->subscription_status === 'trialing' && $coach->subscription_ends_at
            ? "You’re on {$name}. Nothing is charged until your free trial ends on ".$coach->subscription_ends_at->format('M j, Y').'.'
            : "You’re on {$name}. Your profile stays live on Find a Coach.");
    }

    /** Standard ⇄ Full Access. */
    public function change(Request $request, StripeService $stripe): RedirectResponse
    {
        $coach = $this->coach($request);
        $plan = $this->plan($request);

        if (! $coach->hasPaidPlan()) {
            return back()->with('error', 'Choose a plan first.');
        }

        if ($coach->subscription_plan === $plan) {
            return back()->with('success', 'You’re already on '.Coach::paidPlanName($plan).'.');
        }

        try {
            if ($stripe->enabled() && filled($coach->stripe_subscription_id)) {
                $stripe->changeCoachPlan($coach, $plan);
            } else {
                $coach->forceFill(['subscription_plan' => $plan, 'subscription_cancel_at_period_end' => false])->save();
            }
        } catch (ApiErrorException $e) {
            report($e);

            return back()->with('error', 'Could not change your plan: '.$e->getMessage());
        }

        return back()->with('success', $plan === 'full'
            ? 'You’re on Full Access now. Request a Coach is on.'
            : 'You’re on Standard now. Your profile stays live; Request a Coach is off.');
    }

    /** Cancel at the end of the paid period (the plan stays until then), or undo that. */
    public function update(Request $request, StripeService $stripe): RedirectResponse
    {
        $coach = $this->coach($request);
        $cancel = $request->boolean('cancel');

        if (! $coach->hasPaidPlan()) {
            return back()->with('success', 'You don’t have a paid plan, so there’s nothing to cancel.');
        }

        try {
            if ($stripe->enabled() && filled($coach->stripe_subscription_id)) {
                $stripe->setCoachPlanCancelAtPeriodEnd($coach, $cancel);
            } else {
                $coach->forceFill(['subscription_cancel_at_period_end' => $cancel])->save();
            }
        } catch (ApiErrorException $e) {
            report($e);

            return back()->with('error', 'Could not update your plan: '.$e->getMessage());
        }

        $endsAt = $coach->fresh()->subscription_ends_at?->format('M j, Y');

        return back()->with('success', $cancel
            ? 'Plan cancelled. You stay on Find a Coach until '.($endsAt ?? 'the end of this period').', and won’t be charged again.'
            : 'Your plan will keep renewing.');
    }

    private function nothingToPay(Coach $coach): ?string
    {
        if ($coach->isFoundingCoach()) {
            return 'You’re a Founding Coach, so Full Access is free for life. Nothing to pay.';
        }

        if ($coach->user?->hasComplimentaryMembership()) {
            return 'Your Full Access is complimentary, so there’s nothing to pay.';
        }

        return null;
    }

    private function plan(Request $request): string
    {
        return $request->validate(['plan' => ['required', Rule::in(Coach::PAID_PLANS)]])['plan'];
    }

    private function coach(Request $request): Coach
    {
        $coach = $request->user()?->coach;
        abort_unless($coach instanceof Coach, 404);

        return $coach->loadMissing('user');
    }
}
