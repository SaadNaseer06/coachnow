<?php

namespace App\Services;

use App\Models\Coach;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\ApiErrorException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

class StripeService
{
    private ?StripeClient $client = null;

    public function enabled(): bool
    {
        if (config('coachnow.payments.sample_mode')) {
            return false;
        }

        return filled(config('services.stripe.secret'))
            && filled(config('services.stripe.key'));
    }

    public function sampleMode(): bool
    {
        return (bool) config('coachnow.payments.sample_mode');
    }

    /**
     * True when the configured secret key is a Stripe test key (sk_test_ / rk_test_).
     */
    public function testMode(): bool
    {
        $secret = (string) config('services.stripe.secret');

        return str_starts_with($secret, 'sk_test_') || str_starts_with($secret, 'rk_test_');
    }

    public function client(): StripeClient
    {
        if (! $this->enabled()) {
            throw new \RuntimeException('Stripe is not configured.');
        }

        return $this->client ??= new StripeClient((string) config('services.stripe.secret'));
    }

    public function publishableKey(): ?string
    {
        return config('services.stripe.key');
    }

    public function ensureCustomer(User $user): string
    {
        if (filled($user->stripe_customer_id)) {
            // Customer IDs saved under other keys (live vs test, or another account)
            // fail with "No such customer" — recreate instead of blocking checkout.
            try {
                $existing = $this->client()->customers->retrieve((string) $user->stripe_customer_id);
                if (! ($existing->deleted ?? false)) {
                    return (string) $user->stripe_customer_id;
                }
            } catch (InvalidRequestException $e) {
                if ($e->getStripeCode() !== 'resource_missing') {
                    throw $e;
                }
            }

            Log::info('Recreating missing Stripe customer', ['user_id' => $user->id]);
        }

        $customer = $this->client()->customers->create([
            'email' => $user->email,
            'name' => $user->name,
            'metadata' => [
                'user_id' => (string) $user->id,
                'role' => (string) $user->role,
            ],
        ]);

        $user->forceFill(['stripe_customer_id' => $customer->id])->save();

        return $customer->id;
    }

    /**
     * Charge the CoachNear booking fee. It goes to CoachNear; the session itself is paid to the coach.
     *
     * @param  array<string, string>  $metadata
     */
    public function createFeePaymentIntent(User $payer, int $amountCents, string $description, array $metadata = []): \Stripe\PaymentIntent
    {
        return $this->client()->paymentIntents->create([
            'amount' => $amountCents,
            'currency' => config('services.stripe.currency', 'usd'),
            'customer' => $this->ensureCustomer($payer),
            'description' => $description,
            'metadata' => $metadata,
            'automatic_payment_methods' => [
                'enabled' => true,
                'allow_redirects' => 'never',
            ],
            // Cards, Apple Pay and Google Pay only: no pay-later on a $2 fee, and no bank debits,
            // which take days to clear and would hold up the booking. Link is hidden in the form.
            'excluded_payment_method_types' => ['klarna', 'affirm', 'afterpay_clearpay', 'us_bank_account', 'cashapp', 'amazon_pay', 'crypto'],
        ]);
    }

    /**
     * Lets Stripe's card form show the parent's saved cards and offer to save a new one.
     * Card details stay with Stripe.
     */
    public function createCardSession(User $user): string
    {
        $session = $this->client()->customerSessions->create([
            'customer' => $this->ensureCustomer($user),
            'components' => [
                'payment_element' => [
                    'enabled' => true,
                    'features' => [
                        'payment_method_redisplay' => 'enabled',
                        'payment_method_save' => 'enabled',
                        'payment_method_save_usage' => 'on_session',
                        'payment_method_remove' => 'enabled',
                    ],
                ],
            ],
        ]);

        return (string) $session->client_secret;
    }

    /**
     * Full or partial refund. The same idempotency key never refunds twice.
     *
     * @param  array<string, string>  $metadata
     */
    public function refundPaymentIntent(string $paymentIntentId, int $amountCents, array $metadata = [], ?string $idempotencyKey = null): ?\Stripe\Refund
    {
        if ($amountCents <= 0) {
            return null;
        }

        return $this->client()->refunds->create([
            'payment_intent' => $paymentIntentId,
            'amount' => $amountCents,
            'metadata' => $metadata,
        ], $idempotencyKey ? ['idempotency_key' => $idempotencyKey] : []);
    }

    /**
     * Hosted Stripe Checkout for the parent Family membership (monthly).
     */
    public function createSubscriptionCheckout(User $user, string $successUrl, string $cancelUrl): \Stripe\Checkout\Session
    {
        return $this->client()->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $this->ensureCustomer($user),
            'client_reference_id' => (string) $user->id,
            'line_items' => [[
                'quantity' => 1,
                'price_data' => [
                    'currency' => config('services.stripe.currency', 'usd'),
                    'unit_amount' => (int) round(((float) config('coachnow.subscription.price', 10)) * 100),
                    'recurring' => ['interval' => 'month'],
                    'product_data' => ['name' => (string) config('coachnow.subscription.name', 'CoachNear Family Membership')],
                ],
            ]],
            'subscription_data' => ['metadata' => ['user_id' => (string) $user->id, 'purpose' => 'parent_membership']],
            'metadata' => ['user_id' => (string) $user->id, 'purpose' => 'parent_membership'],
            'custom_text' => ['submit' => ['message' => self::membershipCheckoutTerms()]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ]);
    }

    public static function membershipCheckoutTerms(): string
    {
        $price = number_format((float) config('coachnow.subscription.price', 10), 0);

        return "You'll be charged \${$price} today, then \${$price} every month on your billing date. "
            .'Your membership renews automatically until you cancel. Cancel anytime from your dashboard: '
            .'future charges stop and your access continues until the end of the period you paid for.';
    }

    public function syncSubscriptionFromCheckout(User $user, string $checkoutSessionId): void
    {
        $session = $this->client()->checkout->sessions->retrieve($checkoutSessionId);
        if ((string) ($session->client_reference_id ?? '') !== (string) $user->id || ! $session->subscription) {
            return;
        }

        $this->applySubscription($this->client()->subscriptions->retrieve((string) $session->subscription));
    }

    public function setSubscriptionCancelAtPeriodEnd(User $user, bool $cancel): void
    {
        $subscription = $this->client()->subscriptions->update((string) $user->stripe_subscription_id, [
            'cancel_at_period_end' => $cancel,
        ]);
        $this->applySubscription($subscription);
    }

    /**
     * Copy a Stripe subscription's state onto its user (checkout return + webhooks).
     */
    public function applySubscription(\Stripe\Subscription $subscription): ?User
    {
        // Coach plans share Stripe's subscription events with the Family membership.
        if (($subscription->metadata['purpose'] ?? null) === 'coach_plan') {
            $this->applyCoachSubscription($subscription);

            return null;
        }

        $userId = $subscription->metadata['user_id'] ?? null;
        $user = $userId
            ? User::query()->find($userId)
            : User::query()->where('stripe_subscription_id', $subscription->id)
                ->orWhere('stripe_customer_id', (string) $subscription->customer)
                ->first();

        if (! $user) {
            return null;
        }

        // current_period_end moved onto subscription items in newer API versions.
        $periodEnd = $subscription->current_period_end
            ?? ($subscription->items->data[0]->current_period_end ?? null);

        $user->forceFill([
            'stripe_subscription_id' => $subscription->id,
            'subscription_status' => (string) $subscription->status,
            // Saved in the site's own time zone, like every other date, so the date shown is Stripe's.
            'subscription_ends_at' => $periodEnd ? \Illuminate\Support\Carbon::createFromTimestamp((int) $periodEnd, config('app.timezone')) : null,
            'subscription_cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? false),
        ])->save();

        $this->confirmMembershipOnce($user, (string) $subscription->id);

        return $user;
    }

    /**
     * Checkout's return page and Stripe's webhook both land here, so only whichever
     * claims the subscription first sends the email.
     */
    private function confirmMembershipOnce(User $user, string $subscriptionId): void
    {
        if (! $user->hasPaidMembership()) {
            return;
        }

        $claimed = User::query()
            ->whereKey($user->id)
            ->where(fn ($q) => $q->whereNull('membership_email_sent_for')->orWhere('membership_email_sent_for', '!=', $subscriptionId))
            ->update(['membership_email_sent_for' => $subscriptionId]);

        if ($claimed) {
            app(AppMailer::class)->sendMembershipConfirmed($user);
        }
    }

    // —— Coach plans (Lee, Dec 2026): Standard and Full Access, monthly ——

    /**
     * Hosted Stripe Checkout for a coach plan. During the free trial the card is saved and
     * nothing is charged until the trial ends.
     */
    public function createCoachPlanCheckout(Coach $coach, string $plan, string $successUrl, string $cancelUrl): \Stripe\Checkout\Session
    {
        $user = $coach->user;
        $metadata = ['purpose' => 'coach_plan', 'coach_id' => (string) $coach->id, 'user_id' => (string) $user->id, 'plan' => $plan];
        $subscriptionData = ['metadata' => $metadata];
        if ($trialEnd = self::coachTrialEndFor($coach)) {
            $subscriptionData['trial_end'] = $trialEnd;
        }

        return $this->client()->checkout->sessions->create([
            'mode' => 'subscription',
            'customer' => $this->ensureCustomer($user),
            'client_reference_id' => 'coach-'.$coach->id,
            'line_items' => [['quantity' => 1, 'price_data' => $this->coachPlanPriceData($plan)]],
            'subscription_data' => $subscriptionData,
            'metadata' => $metadata,
            'custom_text' => ['submit' => ['message' => self::coachCheckoutTerms($coach, $plan)]],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ]);
    }

    /**
     * The trial's end as a Unix time, when it's far enough away for Stripe Checkout (it needs
     * at least 48 hours). Null means billing starts today.
     */
    public static function coachTrialEndFor(Coach $coach): ?int
    {
        if (! $coach->isOnFreeTrial() || $coach->trial_ends_at->lt(now()->addHours(49))) {
            return null;
        }

        return $coach->trial_ends_at->getTimestamp();
    }

    public static function coachCheckoutTerms(Coach $coach, string $plan): string
    {
        $price = number_format((float) (Coach::paidPlan($plan)['price'] ?? 0), 0);
        $cancel = 'Cancel anytime from your coach dashboard: future charges stop and your plan continues until the end of the period you paid for.';

        if (self::coachTrialEndFor($coach)) {
            return 'No charge until your free trial ends on '.$coach->trial_ends_at->format('M j, Y').". Then \${$price} every month until you cancel. ".$cancel;
        }

        return "You’ll be charged \${$price} today, then \${$price} every month on your billing date. Your plan renews automatically until you cancel. ".$cancel;
    }

    public function syncCoachPlanFromCheckout(Coach $coach, string $checkoutSessionId): void
    {
        $session = $this->client()->checkout->sessions->retrieve($checkoutSessionId);
        if ((string) ($session->metadata['coach_id'] ?? '') !== (string) $coach->id || ! $session->subscription) {
            return;
        }

        $this->applyCoachSubscription($this->client()->subscriptions->retrieve((string) $session->subscription));
    }

    /** Standard ⇄ Full Access on the same subscription. The difference is settled on the next bill. */
    public function changeCoachPlan(Coach $coach, string $plan): void
    {
        $subscription = $this->client()->subscriptions->retrieve((string) $coach->stripe_subscription_id);
        $item = $subscription->items->data[0] ?? null;
        if (! $item) {
            throw new \RuntimeException('This plan has no subscription item to change.');
        }

        $metadata = ['purpose' => 'coach_plan', 'coach_id' => (string) $coach->id, 'user_id' => (string) $coach->user_id, 'plan' => $plan];

        $this->applyCoachSubscription($this->client()->subscriptions->update($subscription->id, [
            'items' => [['id' => $item->id, 'price_data' => $this->coachPlanPriceData($plan)]],
            'proration_behavior' => 'create_prorations',
            'cancel_at_period_end' => false,
            'metadata' => $metadata,
        ]));
    }

    public function setCoachPlanCancelAtPeriodEnd(Coach $coach, bool $cancel): void
    {
        $this->applyCoachSubscription($this->client()->subscriptions->update((string) $coach->stripe_subscription_id, [
            'cancel_at_period_end' => $cancel,
        ]));
    }

    /** Copy a coach plan's Stripe state onto the coach (checkout return, plan changes, webhooks). */
    public function applyCoachSubscription(\Stripe\Subscription $subscription): ?Coach
    {
        $coachId = $subscription->metadata['coach_id'] ?? null;
        $coach = $coachId
            ? Coach::query()->find($coachId)
            : Coach::query()->where('stripe_subscription_id', $subscription->id)->first();

        if (! $coach) {
            return null;
        }

        // A coach starting a second checkout must not lose track of the plan they already pay for.
        if (filled($coach->stripe_subscription_id) && $coach->stripe_subscription_id !== $subscription->id
            && $coach->hasPaidPlan() && ! in_array((string) $subscription->status, ['active', 'trialing'], true)) {
            return $coach;
        }

        $plan = (string) ($subscription->metadata['plan'] ?? $coach->subscription_plan ?? '');
        $periodEnd = $subscription->current_period_end
            ?? ($subscription->items->data[0]->current_period_end ?? null);

        $coach->forceFill([
            'stripe_subscription_id' => $subscription->id,
            'subscription_plan' => in_array($plan, Coach::PAID_PLANS, true) ? $plan : $coach->subscription_plan,
            'subscription_status' => (string) $subscription->status,
            'subscription_ends_at' => $periodEnd ? Carbon::createFromTimestamp((int) $periodEnd, config('app.timezone')) : null,
            'subscription_cancel_at_period_end' => (bool) ($subscription->cancel_at_period_end ?? false),
        ])->save();

        return $coach;
    }

    /** @return array<string, mixed> */
    private function coachPlanPriceData(string $plan): array
    {
        $details = Coach::paidPlan($plan);
        if (! in_array($plan, Coach::PAID_PLANS, true) || $details === []) {
            throw new \InvalidArgumentException("Unknown coach plan [{$plan}].");
        }

        return [
            'currency' => config('services.stripe.currency', 'usd'),
            'unit_amount' => (int) round(((float) $details['price']) * 100),
            'recurring' => ['interval' => 'month'],
            'product' => $this->coachPlanProduct($plan),
        ];
    }

    /** One Stripe product per plan, made the first time a coach chooses it. */
    private function coachPlanProduct(string $plan): string
    {
        $details = Coach::paidPlan($plan);
        $id = (string) $details['stripe_product'];

        try {
            return $this->client()->products->retrieve($id)->id;
        } catch (InvalidRequestException $e) {
            if (($e->getStripeCode() ?? '') !== 'resource_missing' && $e->getHttpStatus() !== 404) {
                throw $e;
            }
        }

        return $this->client()->products->create([
            'id' => $id,
            'name' => 'CoachNear Coach '.$details['name'],
            'description' => $details['summary'],
        ])->id;
    }

    public function retrievePaymentIntent(string $id): \Stripe\PaymentIntent
    {
        return $this->client()->paymentIntents->retrieve($id);
    }

    public function paymentMethodLabel(?string $paymentMethodId): ?string
    {
        if (! $paymentMethodId) {
            return null;
        }

        try {
            $pm = $this->client()->paymentMethods->retrieve($paymentMethodId);
            $brand = ucfirst((string) ($pm->card->brand ?? 'Card'));
            $last4 = (string) ($pm->card->last4 ?? '••••');

            return $brand.' ···· '.$last4;
        } catch (ApiErrorException) {
            return 'Card on file';
        }
    }
}
