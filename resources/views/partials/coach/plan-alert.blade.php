{{-- Top-of-dashboard notice when the coach is hidden for lack of a plan, or soon will be. --}}
@php
  $planKey = $coach->membershipKey();
  $trialEndingSoon = $planKey === 'trial' && $coach->trial_ends_at && $coach->trial_ends_at->lte(now()->addDays(14));
  $planEnding = in_array($planKey, ['full', 'standard'], true) && $coach->subscription_cancel_at_period_end;
@endphp
@if ($planKey === 'none' || $trialEndingSoon || $planEnding)
  <div class="admin-alert {{ $planKey === 'none' ? 'admin-alert--error' : 'admin-alert--success' }}" role="status" style="margin-bottom:14px;" data-coach-plan-alert="{{ $planKey }}">
    <span class="admin-alert__icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg>
    </span>
    <div class="admin-alert__body">
      @if ($planKey === 'none')
        <p class="admin-alert__label">Your profile is hidden from families</p>
        <p class="admin-alert__text">Your free trial ended on {{ $coach->trial_ends_at?->format('M j, Y') }}. Choose Standard or Full Access to show your profile on Find a Coach again. <a href="#plan" class="font-semibold underline" style="color:inherit;">Choose a plan</a></p>
      @elseif ($trialEndingSoon)
        <p class="admin-alert__label">Your free trial ends on {{ $coach->trial_ends_at->format('M j, Y') }}</p>
        <p class="admin-alert__text">Choose a plan before then to stay on Find a Coach.{{ \App\Services\StripeService::coachTrialEndFor($coach) ? ' Nothing is charged until your trial ends.' : '' }} <a href="#plan" class="font-semibold underline" style="color:inherit;">Choose a plan</a></p>
      @else
        <p class="admin-alert__label">Your plan ends on {{ $coach->subscription_ends_at?->format('M j, Y') }}</p>
        <p class="admin-alert__text">After that your profile is hidden from families. <a href="#plan" class="font-semibold underline" style="color:inherit;">Keep my plan</a></p>
      @endif
    </div>
  </div>
@endif
