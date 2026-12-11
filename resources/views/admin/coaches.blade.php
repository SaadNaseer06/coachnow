@extends('layouts.admin')

@section('title', 'Coaches · Admin')
@section('page_title', 'Coaches')
@section('page_subtitle', 'Approve, edit, and assign coaches to towns')

@section('topbar_actions')
  <button type="button" class="admin-btn admin-btn-primary" data-admin-modal-open="addCoachModal">+ Add Coach</button>
@endsection

@section('content')
@if ($errors->any())
  <div class="admin-alert admin-alert--error" role="alert">
    <span class="admin-alert__icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg>
    </span>
    <div class="admin-alert__body">
      <p class="admin-alert__label">{{ $errors->has('coach') ? 'Couldn’t remove' : 'Couldn’t save' }}</p>
      <ul class="admin-alert__list">
        @foreach ($errors->all() as $error)
          <li>{{ $error }}</li>
        @endforeach
      </ul>
    </div>
  </div>
@endif

<div class="admin-toolbar">
  <form method="GET" action="{{ route('admin.coaches') }}" class="admin-filters" data-auto-filter>
    <input class="admin-input" type="search" name="q" value="{{ $filters['q'] ?? '' }}" placeholder="Search coaches…" autocomplete="off">
    <select class="admin-select" name="status">
      <option value="">All statuses</option>
      <option value="active" @selected(($filters['status'] ?? '') === 'active')>Active</option>
      <option value="pending" @selected(($filters['status'] ?? '') === 'pending')>Pending</option>
      <option value="paused" @selected(($filters['status'] ?? '') === 'paused')>Paused</option>
    </select>
    <select class="admin-select" name="plan">
      <option value="">All plans</option>
      @foreach (\App\Models\Coach::PLANS as $planValue => $planLabel)
        <option value="{{ $planValue }}" @selected(($filters['plan'] ?? '') === $planValue)>{{ $planLabel }}</option>
      @endforeach
    </select>
    <select class="admin-select" name="approval">
      <option value="">All trust</option>
      <option value="flagged" @selected(($filters['approval'] ?? '') === 'flagged')>Ready for review</option>
      <option value="approved" @selected(($filters['approval'] ?? '') === 'approved')>Approved</option>
      <option value="rejected" @selected(($filters['approval'] ?? '') === 'rejected')>Rejected</option>
      <option value="none" @selected(($filters['approval'] ?? '') === 'none')>No badge yet</option>
    </select>
    <select class="admin-select" name="town_id">
      <option value="">All towns</option>
      @foreach ($towns as $town)
        <option value="{{ $town->id }}" @selected((string) ($filters['town_id'] ?? '') === (string) $town->id)>{{ $town->name }}</option>
      @endforeach
      <option value="none" @selected(($filters['town_id'] ?? '') === 'none')>No town</option>
    </select>
  </form>
  <div class="flex items-center gap-3">
    @if (($flaggedCount ?? 0) > 0)
      <a href="{{ route('admin.coaches', ['approval' => 'flagged']) }}" class="text-[12px] font-medium text-amber-700 hover:underline">{{ $flaggedCount }} ready for review</a>
    @endif
    <span class="text-[12px] text-zinc-500">{{ $coaches->total() }} coaches</span>
  </div>
</div>

<div class="admin-card">
  <div class="admin-table-wrap">
    <table class="admin-table" id="coachesTable">
      <thead>
        <tr>
          <th>Coach</th>
          <th>Towns</th>
          <th>Specialty</th>
          <th>Plan</th>
          <th>Trust</th>
          <th>Rate</th>
          <th>Rating</th>
          <th>Status</th>
          <th>Actions</th>
        </tr>
      </thead>
      <tbody>
        @forelse ($coaches as $coach)
          @php
            $statusClass = match ($coach->status) {
              'active' => 'admin-badge-green',
              'pending' => 'admin-badge-amber',
              default => 'admin-badge-zinc',
            };
            $locationName = implode(', ', $coach->townNames());
          @endphp
          <tr>
            <td>
              <div class="admin-person">
                <img src="{{ $coach->photoUrl() }}" alt="">
                <div>
                  <strong>{{ $coach->display_name }}</strong>
                  <span>{{ $coach->user?->email ?? '—' }}</span>
                  <span>Joined {{ $coach->created_at?->format('M j, Y') ?? '—' }}</span>
                  <span>Last sign-in: {{ $coach->user?->last_login_at ? $coach->user->last_login_at->diffForHumans() : 'not recorded yet' }}</span>
                  @if ($coach->user_id && ! empty($possibleDuplicates[$coach->user_id]))
                    <span class="admin-badge admin-badge-amber" style="margin-top:4px" title="Same phone number or name as: {{ implode(', ', $possibleDuplicates[$coach->user_id]) }}">Possible duplicate</span>
                    <span style="font-size:11px">Matches {{ implode(', ', $possibleDuplicates[$coach->user_id]) }}</span>
                  @endif
                </div>
              </div>
            </td>
            <td>{{ $locationName !== '' ? $locationName : '—' }}</td>
            <td>{{ $coach->specialty ?? '—' }}</td>
            <td>
              @php
                $planKey = $coach->plan ?? 'standard';
                $planBadge = in_array($planKey, ['founding', 'trial', 'plus', 'premium'], true) ? 'admin-badge-green' : 'admin-badge-zinc';
              @endphp
              <div class="flex flex-col items-start gap-1.5">
                <span class="admin-badge {{ $planBadge }}">{{ $coach->planLabel() }}</span>
                @if ($coach->user)
                  @if ($coach->user->hasComplimentaryMembership())
                    <span class="admin-badge admin-badge-green" style="white-space:nowrap">{{ $coach->user->membership_complimentary_until ? 'Member until '.$coach->user->membership_complimentary_until->format('M j, Y') : 'Lifetime member' }}</span>
                    <form method="POST" action="{{ route('admin.coaches.complimentary', $coach) }}">
                      @csrf
                      <input type="hidden" name="duration" value="end">
                      <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm" style="white-space:nowrap" data-loading-text="Saving…">End membership</button>
                    </form>
                  @else
                    @include('partials.admin.complimentary-form', ['action' => route('admin.coaches.complimentary', $coach), 'label' => 'Give membership'])
                  @endif
                @endif
              </div>
            </td>
            <td>
              @if ($coach->isCoachNowApproved())
                <span class="admin-badge admin-badge-green">Approved</span>
              @elseif (($coach->approval_status ?? 'none') === 'flagged')
                <span class="admin-badge admin-badge-amber">Review</span>
              @elseif (($coach->approval_status ?? 'none') === 'rejected')
                <span class="admin-badge admin-badge-zinc">Rejected</span>
              @else
                <span class="text-[11px] text-zinc-400">—</span>
              @endif
              @if ($coach->isCoachNowVerified())
                <span class="block text-[10px] text-emerald-700 mt-1">Verified</span>
              @endif
              @if ($coach->isFoundingCoach())
                <span class="admin-founding" title="Shows on their card, Find a Coach and their profile page">
                  <svg width="11" height="11" viewBox="0 0 24 24" fill="currentColor" aria-hidden="true"><path d="m12 2 3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                  Founding Coach since {{ $coach->founding_coach_at->format('M j, Y') }}
                </span>
              @endif
            </td>
            <td>{{ $coach->rate !== null ? '$'.number_format((float) $coach->rate, 0) : '—' }}</td>
            <td>{{ $coach->rating ? number_format((float) $coach->rating, 1) : '—' }}</td>
            <td><span class="admin-badge {{ $statusClass }}">{{ ucfirst($coach->status) }}</span>
              @if ($coach->status !== 'active')
                <span class="block text-[10px] text-zinc-400 mt-1">Hidden on Find a Coach</span>
              @elseif (! $coach->isReadyForListing())
                <span class="block text-[10px] text-amber-600 mt-1">Profile incomplete</span>
              @endif
            </td>
            <td>
              <div class="admin-coach-actions">
              @if ($coach->status === 'pending')
                <form method="POST" action="{{ route('admin.coaches.status', $coach) }}" class="inline">
                  @csrf
                  @method('PATCH')
                  <input type="hidden" name="status" value="active">
                  <button type="submit" class="admin-btn admin-btn-primary admin-btn-sm" data-loading-text="Approving…" @disabled(! $coach->isReadyForListing()) title="{{ $coach->isReadyForListing() ? 'Publish on Find a Coach' : 'Profile incomplete: '.implode(', ', $coach->missingListingFields()) }}">Approve</button>
                </form>
                <form method="POST" action="{{ route('admin.coaches.status', $coach) }}" class="inline">
                  @csrf
                  @method('PATCH')
                  <input type="hidden" name="status" value="paused">
                  <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm" data-loading-text="Declining…">Decline</button>
                </form>
              @else
                <button type="button" class="admin-btn admin-btn-ghost admin-btn-sm" data-admin-modal-open="editCoachModal-{{ $coach->id }}">Edit</button>
                @if (($coach->approval_status ?? 'none') === 'flagged')
                  <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}" class="inline">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="action" value="approve">
                    <button type="submit" class="admin-btn admin-btn-primary admin-btn-sm" data-loading-text="Approving…">Badge</button>
                  </form>
                  <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}" class="inline">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="action" value="reject">
                    <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm" data-loading-text="Rejecting…">Reject</button>
                  </form>
                @endif
                @if ($coach->status === 'active')
                  <form method="POST" action="{{ route('admin.coaches.status', $coach) }}" class="inline" data-pause-form data-no-busy @if(($coach->upcoming_commitments_count ?? $coach->upcoming_bookings_count ?? 0) > 0) data-upcoming="{{ $coach->upcoming_commitments_count ?? $coach->upcoming_bookings_count }}" @endif>
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="status" value="paused">
                    <input type="hidden" name="force" value="0">
                    <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm" data-loading-text="Pausing…">Pause</button>
                  </form>
                @else
                  <form method="POST" action="{{ route('admin.coaches.status', $coach) }}" class="inline">
                    @csrf
                    @method('PATCH')
                    <input type="hidden" name="status" value="active">
                    <button type="submit" class="admin-btn admin-btn-primary admin-btn-sm" data-loading-text="Activating…" @disabled(! $coach->isReadyForListing())>Activate</button>
                  </form>
                @endif
              @endif
              <form method="POST" action="{{ route('admin.coaches.founding', $coach) }}" class="inline">
                @csrf
                @method('PATCH')
                <input type="hidden" name="founding" value="{{ $coach->isFoundingCoach() ? '0' : '1' }}">
                <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm" data-loading-text="Saving…">{{ $coach->isFoundingCoach() ? 'Remove Founding badge' : 'Make Founding Coach' }}</button>
              </form>
              @if (! $coach->user?->isAdmin())
                <form method="POST" action="{{ route('admin.coaches.destroy', $coach) }}" class="inline" data-remove-coach data-name="{{ $coach->display_name }}" data-email="{{ $coach->user?->email ?? 'no login' }}" data-upcoming="{{ $coach->upcoming_commitments_count ?? 0 }}">
                  @csrf
                  @method('DELETE')
                  <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm admin-btn-danger" data-loading-text="Removing…">Remove</button>
                </form>
              @endif
              </div>
            </td>
          </tr>
        @empty
          <tr>
            <td colspan="9" class="text-center text-zinc-500 py-8">No coaches match these filters.</td>
          </tr>
        @endforelse
      </tbody>
    </table>
  </div>
  @include('partials.admin.pagination', ['paginator' => $coaches])
</div>

@foreach ($coaches as $coach)
  <div class="admin-modal" id="editCoachModal-{{ $coach->id }}" aria-hidden="true">
    <div class="admin-modal__backdrop" data-admin-modal-close></div>
    <div class="admin-modal__panel" role="dialog" aria-modal="true" aria-labelledby="editCoachTitle-{{ $coach->id }}">
      <div class="admin-modal__header">
        <div>
          <h2 id="editCoachTitle-{{ $coach->id }}">Edit {{ $coach->display_name }}</h2>
          <p>Update listing details and publish status.</p>
        </div>
        <button type="button" class="admin-modal__close" data-admin-modal-close aria-label="Close">&times;</button>
      </div>
      <form method="POST" action="{{ route('admin.coaches.update', $coach) }}" class="admin-modal__body">
        @csrf
        @method('PATCH')
        <div class="admin-form-grid">
          <label class="admin-field">
            <span>Display name</span>
            <input class="admin-input" type="text" name="display_name" value="{{ old('display_name', $coach->display_name) }}" required maxlength="120">
          </label>
          <label class="admin-field">
            <span>Mobile phone</span>
            <input class="admin-input" type="tel" name="phone" value="{{ old('phone', $coach->user?->phone) }}" maxlength="40" placeholder="(951) 555-0100">
          </label>
          @php
            $editTowns = collect(old('towns', $coach->towns->pluck('id')->all()))->map(fn ($id) => (int) $id);
          @endphp
          <div class="admin-field admin-field--full">
            <span>Towns</span>
            <div class="coach-multi-check">
              @foreach ($towns as $town)
                <label class="coach-multi-check__item">
                  <input type="checkbox" name="towns[]" value="{{ $town->id }}" @checked($editTowns->contains($town->id))>
                  <span>{{ $town->name }}</span>
                </label>
              @endforeach
            </div>
          </div>
          <label class="admin-field">
            <span>Sport</span>
            <select class="admin-select" name="sport" required>
              <option value="">Select sport…</option>
              @foreach (\App\Models\User::SPORTS as $sport)
                <option value="{{ $sport }}" @selected(old('sport', $coach->sport) === $sport)>{{ $sport }}</option>
              @endforeach
            </select>
          </label>
          <label class="admin-field">
            <span>Specialty</span>
            <select class="admin-select" name="specialty" required>
              <option value="">Select specialty…</option>
              @foreach (\App\Models\Coach::SPECIALTIES as $specialty)
                <option value="{{ $specialty }}" @selected(old('specialty', $coach->specialty) === $specialty)>{{ $specialty }}</option>
              @endforeach
            </select>
          </label>
          <label class="admin-field">
            <span>Ages</span>
            <input class="admin-input" type="text" name="ages" value="{{ old('ages', $coach->ages) }}" maxlength="80" placeholder="Ages 8–14">
          </label>
          <label class="admin-field">
            <span>Rate ($ / session)</span>
            <input class="admin-input" type="number" name="rate" value="{{ old('rate', $coach->rate !== null ? (int) $coach->rate : '50') }}" required min="0" max="9999" step="1">
          </label>
          <label class="admin-field">
            <span>Status</span>
            <select class="admin-select" name="status" required>
              <option value="active" @selected(old('status', $coach->status) === 'active')>Active</option>
              <option value="pending" @selected(old('status', $coach->status) === 'pending')>Pending</option>
              <option value="paused" @selected(old('status', $coach->status) === 'paused')>Paused</option>
            </select>
          </label>
          <label class="admin-field">
            <span>Subscription plan</span>
            <select class="admin-select" name="plan" required>
              @foreach (\App\Models\Coach::PLANS as $planValue => $planLabel)
                <option value="{{ $planValue }}" @selected(old('plan', $coach->plan ?? 'standard') === $planValue)>{{ $planLabel }}</option>
              @endforeach
            </select>
            <span class="admin-field-hint" style="display:block;margin-top:6px;font-size:12px;color:#71717a">Changing plan does not affect payout/bank setup.</span>
          </label>
          <label class="admin-field">
            <span>CoachNear Approved</span>
            <select class="admin-select" name="approval_status" required>
              <option value="none" @selected(old('approval_status', $coach->approval_status ?? 'none') === 'none')>None</option>
              <option value="flagged" @selected(old('approval_status', $coach->approval_status ?? 'none') === 'flagged')>Flagged for review</option>
              <option value="approved" @selected(old('approval_status', $coach->approval_status ?? 'none') === 'approved')>Approved</option>
              <option value="rejected" @selected(old('approval_status', $coach->approval_status ?? 'none') === 'rejected')>Rejected</option>
            </select>
          </label>
          <label class="admin-field">
            <span>Background check</span>
            <select class="admin-select" name="background_check_status" required>
              <option value="none" @selected(old('background_check_status', $coach->background_check_status ?? 'none') === 'none')>None</option>
              <option value="pending" @selected(old('background_check_status', $coach->background_check_status ?? 'none') === 'pending')>Pending</option>
              <option value="clear" @selected(old('background_check_status', $coach->background_check_status ?? 'none') === 'clear')>Clear (provider confirmed)</option>
            </select>
          </label>
          <label class="admin-field">
            <span>Check provider</span>
            <input class="admin-input" type="text" name="background_check_provider" maxlength="120" value="{{ old('background_check_provider', $coach->background_check_provider) }}" placeholder="e.g. NCSI">
          </label>
          <label class="admin-field">
            <span>Date checked</span>
            <input class="admin-input" type="date" name="background_check_date" max="{{ now()->toDateString() }}" value="{{ old('background_check_date', $coach->background_check_date?->toDateString()) }}">
          </label>
          <p class="admin-field--full text-[12px] text-zinc-500">Parents see “Background check verified” only when this is Clear, with the provider and date. Set it only after the provider confirms the coach met the screening criteria.</p>
          <label class="admin-field admin-field--full" style="display:flex;align-items:center;gap:8px">
            <input type="checkbox" name="verified" value="1" @checked(old('verified', (bool) $coach->verified_at))>
            <span>Profile Verified badge (not a background check)</span>
          </label>
          <label class="admin-field admin-field--full">
            <span>Experience</span>
            <select class="admin-select" name="experience">
              <option value="">Select…</option>
              @foreach (\App\Models\Coach::EXPERIENCE_OPTIONS as $option)
                <option value="{{ $option }}" @selected(old('experience', $coach->experience) === $option)>{{ $option }}</option>
              @endforeach
            </select>
          </label>
          <label class="admin-field admin-field--full">
            <span>Bio</span>
            <textarea class="admin-input admin-textarea" name="bio" rows="3" maxlength="2000">{{ old('bio', $coach->bio) }}</textarea>
          </label>
        </div>
        <div class="admin-modal__footer" style="flex-wrap:wrap;gap:8px">
          <button type="button" class="admin-btn admin-btn-ghost" data-admin-modal-close>Cancel</button>
          <button type="submit" class="admin-btn admin-btn-primary" data-loading-text="Saving…">Save changes</button>
        </div>
      </form>
      <div class="admin-modal__body" style="padding-top:0;border-top:1px solid #e5e5e5">
        <p class="text-[12px] text-zinc-500 mb-2">Quick trust actions</p>
        <div style="display:flex;flex-wrap:wrap;gap:8px">
          <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="approve">
            <button type="submit" class="admin-btn admin-btn-primary admin-btn-sm">Grant Approved</button>
          </form>
          <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="verify">
            <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm">Grant Verified</button>
          </form>
          <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="founding">
            <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm">Founding Free</button>
          </form>
          <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="trial">
            <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm">Free Trial</button>
          </form>
          <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="standard">
            <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm">Standard</button>
          </form>
          <form method="POST" action="{{ route('admin.coaches.approval', $coach) }}">
            @csrf
            @method('PATCH')
            <input type="hidden" name="action" value="premium">
            <button type="submit" class="admin-btn admin-btn-ghost admin-btn-sm">Premium</button>
          </form>
        </div>
      </div>
    </div>
  </div>
@endforeach

@php
  $reopenAddCoach = $errors->any() && old('_form') === 'add_coach';
@endphp
<div class="admin-modal{{ $reopenAddCoach ? ' is-open' : '' }}" id="addCoachModal" aria-hidden="{{ $reopenAddCoach ? 'false' : 'true' }}">
  <div class="admin-modal__backdrop" data-admin-modal-close></div>
  <div class="admin-modal__panel" role="dialog" aria-modal="true" aria-labelledby="addCoachTitle">
    <div class="admin-modal__header">
      <div>
        <h2 id="addCoachTitle">Add Coach</h2>
        <p>Create a login and assign the coach to a park.</p>
      </div>
      <button type="button" class="admin-modal__close" data-admin-modal-close aria-label="Close">&times;</button>
    </div>
    <form method="POST" action="{{ route('admin.coaches.store') }}" class="admin-modal__body">
      @csrf
      <input type="hidden" name="_form" value="add_coach">
      <div class="admin-form-grid">
        <label class="admin-field">
          <span>Full name</span>
          <input class="admin-input" type="text" name="name" value="{{ old('name') }}" required maxlength="120" placeholder="e.g. Alex Rivera">
        </label>
        <label class="admin-field">
          <span>Email</span>
          <input class="admin-input" type="email" name="email" value="{{ old('email') }}" required maxlength="255" placeholder="coach@email.com">
        </label>
        <label class="admin-field">
          <span>Mobile phone</span>
          <input class="admin-input" type="tel" name="phone" value="{{ old('phone') }}" required maxlength="40" placeholder="(951) 555-0100">
        </label>
        <label class="admin-field">
          <span>Password</span>
          <input class="admin-input" type="password" name="password" required minlength="8" placeholder="Min. 8 characters">
        </label>
        @php
          $newTowns = collect(old('towns', []))->map(fn ($id) => (int) $id);
        @endphp
        <div class="admin-field admin-field--full">
          <span>Towns</span>
          <div class="coach-multi-check">
            @foreach ($towns as $town)
              <label class="coach-multi-check__item">
                <input type="checkbox" name="towns[]" value="{{ $town->id }}" @checked($newTowns->contains($town->id))>
                <span>{{ $town->name }}</span>
              </label>
            @endforeach
          </div>
        </div>
        <label class="admin-field">
          <span>Sport</span>
          <select class="admin-select" name="sport" required>
            <option value="">Select sport…</option>
            @foreach (\App\Models\User::SPORTS as $sport)
              <option value="{{ $sport }}" @selected(old('sport') === $sport)>{{ $sport }}</option>
            @endforeach
          </select>
        </label>
        <label class="admin-field">
          <span>Specialty</span>
          <select class="admin-select" name="specialty" required>
            <option value="">Select specialty…</option>
            @foreach (\App\Models\Coach::SPECIALTIES as $specialty)
              <option value="{{ $specialty }}" @selected(old('specialty') === $specialty)>{{ $specialty }}</option>
            @endforeach
          </select>
        </label>
        <label class="admin-field">
          <span>Ages</span>
          <input class="admin-input" type="text" name="ages" value="{{ old('ages') }}" maxlength="80" placeholder="Ages 8–14">
        </label>
        <label class="admin-field">
          <span>Rate ($ / session)</span>
          <input class="admin-input" type="number" name="rate" value="{{ old('rate') }}" required min="0" max="9999" step="1" placeholder="50">
        </label>
        <label class="admin-field">
          <span>Status</span>
          <select class="admin-select" name="status" required>
            <option value="active" @selected(old('status', 'active') === 'active')>Active</option>
            <option value="pending" @selected(old('status') === 'pending')>Pending</option>
            <option value="paused" @selected(old('status') === 'paused')>Paused</option>
          </select>
        </label>
        <label class="admin-field admin-field--full">
          <span>Experience</span>
          <select class="admin-select" name="experience">
            <option value="">Select…</option>
            @foreach (\App\Models\Coach::EXPERIENCE_OPTIONS as $option)
              <option value="{{ $option }}" @selected(old('experience') === $option)>{{ $option }}</option>
            @endforeach
          </select>
        </label>
        <label class="admin-field admin-field--full">
          <span>Bio</span>
          <textarea class="admin-input admin-textarea" name="bio" rows="3" maxlength="2000" placeholder="Short intro for the public profile">{{ old('bio') }}</textarea>
        </label>
      </div>
      <div class="admin-modal__footer">
        <button type="button" class="admin-btn admin-btn-ghost" data-admin-modal-close>Cancel</button>
        <button type="submit" class="admin-btn admin-btn-primary" data-loading-text="Saving…">Save Coach</button>
      </div>
    </form>
  </div>
</div>
@endsection

@push('scripts')
<script>
  document.querySelectorAll('[data-remove-coach]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
      if (form.dataset.confirmed === '1') return;
      event.preventDefault();
      window.CoachNowBusy?.clearFormBusy(form);

      const upcoming = Number(form.dataset.upcoming || 0);
      if (upcoming > 0) {
        const note = `${form.dataset.name} has ${upcoming} upcoming session${upcoming === 1 ? '' : 's'}. Pause them first (that cancels their upcoming sessions), then remove the account.`;
        if (window.CoachNowDialog?.alert) {
          await window.CoachNowDialog.alert({ title: 'Pause first', message: note });
        } else {
          window.alert(note);
        }
        return;
      }

      const message = `This permanently deletes ${form.dataset.name} (${form.dataset.email}): their login, profile, photo, availability, past bookings, reports and videos. This can’t be undone.`;
      const ok = window.CoachNowDialog?.confirm
        ? await window.CoachNowDialog.confirm({ title: 'Remove this coach?', message, confirmLabel: 'Remove coach', cancelLabel: 'Keep it' })
        : window.confirm(message);
      if (!ok) return;

      form.dataset.confirmed = '1';
      const btn = form.querySelector('button[type="submit"]');
      window.CoachNowBusy?.setBusy(btn, { label: 'Removing…' });
      form.submit();
    });
  });

  document.querySelectorAll('[data-pause-form]').forEach((form) => {
    form.addEventListener('submit', async (event) => {
      if (form.dataset.pauseConfirmed === '1') return;
      event.preventDefault();
      window.CoachNowBusy?.clearFormBusy(form);

      const upcoming = Number(form.dataset.upcoming || 0);
      const forceInput = form.querySelector('input[name="force"]');
      let ok = true;

      if (upcoming > 0) {
        if (!window.CoachNowDialog?.confirm) {
          return;
        }

        ok = await window.CoachNowDialog.confirm({
          title: 'Pause this coach?',
          message: `This coach has ${upcoming} upcoming session${upcoming === 1 ? '' : 's'}. Pausing hides them from Find a Coach and suspends those sessions.`,
          confirmLabel: 'Pause and suspend',
          cancelLabel: 'Keep active',
        });
      }

      if (!ok) {
        window.CoachNowBusy?.clearFormBusy(form);
        return;
      }

      if (forceInput) forceInput.value = '1';
      form.dataset.pauseConfirmed = '1';
      const pauseBtn = event.submitter || form.querySelector('button[type="submit"]');
      window.CoachNowBusy?.setBusy(pauseBtn, { label: pauseBtn?.getAttribute('data-loading-text') || 'Pausing…' });
      form.submit();
    });
  });
</script>
@endpush
