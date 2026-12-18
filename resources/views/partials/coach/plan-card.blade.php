{{-- Coach plan (Lee, Dec 2026): 90-day Full Access trial, then Standard or Full Access. Founding Coaches never pay. --}}
@php
  $planKey = $coach->membershipKey();
  $paidPlan = $coach->hasPaidPlan() ? (string) $coach->subscription_plan : null;
  $otherPlan = $paidPlan === 'full' ? 'standard' : 'full';
  $choosing = in_array($planKey, ['trial', 'none'], true);
  $date = fn ($at) => $at?->format('M j, Y');
@endphp
<section class="admin-card coach-plan" id="plan" style="margin-top:16px" data-coach-plan="{{ $planKey }}">
  <div class="admin-card-header">
    <div>
      <h2>Your CoachNear plan</h2>
      <p>
        @switch($planKey)
          @case('founding') Founding Coach: Full Access is free for life. @break
          @case('complimentary') Complimentary Full Access {{ $coach->user->membership_complimentary_until ? 'until '.$date($coach->user->membership_complimentary_until) : 'for life' }}. Nothing to pay. @break
          @case('full') @case('standard')
            {{ \App\Models\Coach::paidPlanName($paidPlan) }} · {{ \App\Models\Coach::paidPlanPrice($paidPlan) }}.
            @if ($coach->subscription_cancel_at_period_end)
              Cancelled: ends {{ $date($coach->subscription_ends_at) }}.
            @elseif ($coach->subscription_status === 'trialing')
              First charge {{ $date($coach->subscription_ends_at) }}, when your free trial ends.
            @else
              Renews {{ $date($coach->subscription_ends_at) }}.
            @endif
            @break
          @case('trial') Free trial: Full Access until {{ $date($coach->trial_ends_at) }}. @break
          @default Your free trial ended on {{ $date($coach->trial_ends_at) }}. Your profile is hidden until you choose a plan.
        @endswitch
      </p>
    </div>
  </div>
  <div class="admin-card-body">
    @if (in_array($planKey, ['founding', 'complimentary'], true))
      <p class="coach-plan__text">Your profile, calendar, bookings, Open Group Sessions, player reports and Request a Coach are all on.</p>
      @if ($paidPlan && ! $coach->subscription_cancel_at_period_end)
        <div class="coach-plan__row">
          <p class="coach-plan__text">You still have a paid {{ \App\Models\Coach::paidPlanName($paidPlan) }} plan you don’t need.</p>
          <form method="POST" action="{{ route('coach.plan.update') }}">
            @csrf
            <input type="hidden" name="cancel" value="1">
            <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm" data-loading-text="Cancelling…">Cancel paid plan</button>
          </form>
        </div>
      @endif
    @elseif ($paidPlan)
      <p class="coach-plan__text">{{ config('coachnow.coach_plans.'.$paidPlan.'.summary') }}</p>
      <div class="coach-plan__actions">
        @unless ($coach->subscription_cancel_at_period_end)
          <form method="POST" action="{{ route('coach.plan.change') }}">
            @csrf
            <input type="hidden" name="plan" value="{{ $otherPlan }}">
            <button type="submit" class="admin-btn {{ $otherPlan === 'full' ? 'admin-btn-primary' : 'admin-btn-ghost' }} admin-btn-sm" data-loading-text="Switching…">
              {{ $otherPlan === 'full' ? 'Upgrade to Full Access' : 'Switch to Standard' }} · {{ \App\Models\Coach::paidPlanPrice($otherPlan) }}
            </button>
          </form>
        @endunless
        <form method="POST" action="{{ route('coach.plan.update') }}">
          @csrf
          <input type="hidden" name="cancel" value="{{ $coach->subscription_cancel_at_period_end ? '0' : '1' }}">
          <button type="submit" class="admin-btn {{ $coach->subscription_cancel_at_period_end ? 'admin-btn-primary' : 'admin-btn-ghost' }} admin-btn-sm" data-loading-text="Saving…">
            {{ $coach->subscription_cancel_at_period_end ? 'Keep my plan' : 'Cancel plan' }}
          </button>
        </form>
      </div>
      @if ($otherPlan === 'full' && ! $coach->subscription_cancel_at_period_end)
        <p class="coach-plan__hint">Full Access adds Request a Coach. The difference is added to your next bill.</p>
      @endif
    @endif

    @if ($choosing)
      <p class="coach-plan__text">
        @if ($planKey === 'trial')
          Choose a plan before {{ $date($coach->trial_ends_at) }} to stay on Find a Coach.{{ \App\Services\StripeService::coachTrialEndFor($coach) ? ' Nothing is charged until your trial ends.' : '' }}
        @else
          Choose a plan to show your profile on Find a Coach again.
        @endif
      </p>
      <div class="coach-plan__options">
        @foreach (\App\Models\Coach::PAID_PLANS as $option)
          <div class="coach-plan__option {{ $option === 'full' ? 'is-featured' : '' }}">
            <div class="coach-plan__option-head">
              <strong>{{ \App\Models\Coach::paidPlanName($option) }}</strong>
              <span>{{ \App\Models\Coach::paidPlanPrice($option) }}</span>
            </div>
            <p>{{ config('coachnow.coach_plans.'.$option.'.summary') }}</p>
            <form method="POST" action="{{ route('coach.plan.checkout') }}">
              @csrf
              <input type="hidden" name="plan" value="{{ $option }}">
              <button type="submit" class="admin-btn {{ $option === 'full' ? 'admin-btn-primary' : 'admin-btn-ghost' }} admin-btn-sm" data-loading-text="Opening checkout…">Choose {{ \App\Models\Coach::paidPlanName($option) }}</button>
            </form>
          </div>
        @endforeach
      </div>
    @endif
  </div>
</section>

@once
  <style>
    .coach-plan__text { margin: 0 0 10px; font-size: 13px; line-height: 1.5; color: #3f3f46; }
    .coach-plan__hint { margin: 8px 0 0; font-size: 12px; color: #71717a; }
    .coach-plan__row { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 10px; }
    .coach-plan__row .coach-plan__text { margin: 0; }
    .coach-plan__actions { display: flex; flex-wrap: wrap; gap: 8px; }
    .coach-plan__options { display: grid; grid-template-columns: repeat(auto-fit, minmax(220px, 1fr)); gap: 12px; }
    .coach-plan__option { display: flex; flex-direction: column; gap: 8px; padding: 14px; border: 1px solid #e4e4e7; border-radius: 10px; background: #fff; }
    .coach-plan__option.is-featured { border-color: #18181b; }
    .coach-plan__option-head { display: flex; align-items: baseline; justify-content: space-between; gap: 8px; }
    .coach-plan__option-head strong { font-size: 14px; color: #18181b; }
    .coach-plan__option-head span { font-size: 13px; font-weight: 600; color: #18181b; white-space: nowrap; }
    .coach-plan__option p { flex: 1; margin: 0; font-size: 12.5px; line-height: 1.5; color: #52525b; }
    .coach-plan__option form { margin-top: 4px; }
  </style>
@endonce
