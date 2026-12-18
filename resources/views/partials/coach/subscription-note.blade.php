@php($planCoach = auth()->user()?->coach)
<div class="coach-sub-note">
  <div class="coach-sub-note__icon">
    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
  </div>
  <div>
    <strong>{{ $planCoach ? 'Your plan: '.$planCoach->membershipSummary() : 'Your CoachNear plan' }}</strong>
    <p>{{ $subscriptionNote ?? 'Player reports and skill tracking are part of every plan.' }}</p>
  </div>
  <a href="{{ route('coach.dashboard') }}#plan" class="admin-btn admin-btn-ghost admin-btn-sm">Manage plan</a>
</div>
