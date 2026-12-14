@extends('layouts.app')

@section('title', 'Player Dashboard | CoachNear')
@section('meta_description', 'Track development progress, review coach reports, and get personalized training guidance in your CoachNear player dashboard.')

@push('styles')
  <link rel="stylesheet" href="{{ asset('assets/css/find-a-coach.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/css/inner-pages.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/css/player-dashboard.css') }}?v={{ @filemtime(public_path('assets/css/player-dashboard.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/video-player-modal.css') }}?v={{ @filemtime(public_path('assets/css/video-player-modal.css')) ?: time() }}">
@endpush

@section('content')
<main class="player-dash">
  {{-- Hero --}}
  <section id="hero"
    class="player-dash-hero relative pt-[106px] pb-28 lg:pb-32 min-h-[500px] lg:min-h-[560px] flex items-end bg-zinc-950 text-white overflow-hidden"
    style="background-image:
      linear-gradient(90deg, rgba(12,13,14,0.88) 0%, rgba(12,13,14,0.62) 38%, rgba(12,13,14,0.18) 72%, rgba(12,13,14,0.04) 100%),
      linear-gradient(180deg, rgba(12,13,14,0.08) 0%, rgba(12,13,14,0.35) 55%, rgba(12,13,14,0.96) 100%),
      url('{{ asset('assets/hero-bg.png') }}');
      background-size: cover;
      background-position: center bottom;">

    <div class="relative z-10 max-w-[1220px] mx-auto px-6 sm:px-8 lg:px-12 xl:px-16 pt-8 lg:pt-10 w-full">
      <div class="flex justify-end mb-5 lg:mb-6">
        <div class="player-notify hero-fade-target" style="--hero-delay:40ms" data-player-notify>
          <button type="button" class="player-notify__btn" id="playerNotifyBtn" aria-label="Notifications" aria-expanded="false" aria-controls="playerNotifyPanel">
            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/><path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/></svg>
            <span class="player-notify__badge" data-notify-badge>{{ $upcomingBookings->count() + $activeRequestCount }}</span>
          </button>

          <div class="player-notify__panel" id="playerNotifyPanel" hidden>
            <div class="player-notify__head">
              <div>
                <p class="player-notify__title">Notifications</p>
                <p class="player-notify__sub">Bookings and your coach requests</p>
              </div>
              <button type="button" class="player-notify__mark" data-notify-mark>Mark all read</button>
            </div>

            <div class="player-notify__list">
              @forelse ($upcomingBookings->take(2) as $booking)
                <a href="#recent-sessions" class="player-notify__item is-unread" data-notify-item>
                  <span class="player-notify__dot"></span>
                  <span class="player-notify__body">
                    <strong>Upcoming {{ strtolower($booking->session_type ?? 'session') }}</strong>
                    <span>{{ $booking->whenLabel() }}@if($booking->location) · {{ $booking->location->name }}@endif</span>
                    <em>{{ $booking->coach?->display_name ?? 'Coach' }}</em>
                  </span>
                </a>
              @empty
                <a href="{{ route('request-session') }}" class="player-notify__item is-unread" data-notify-item>
                  <span class="player-notify__dot"></span>
                  <span class="player-notify__body">
                    <strong>No upcoming sessions yet</strong>
                    <span>Request a coach or join an open group nearby</span>
                    <em>Browse now</em>
                  </span>
                </a>
              @endforelse
              @foreach ($sessionRequests->whereIn('status', ['open', 'hosted', 'awaiting_deposit', 'confirmed'])->take(3) as $req)
                <a href="#my-requests" class="player-notify__item {{ $req['status'] === 'open' ? 'is-unread' : '' }}" data-notify-item>
                  <span class="player-notify__dot {{ $req['status'] === 'open' ? '' : 'is-muted' }}"></span>
                  <span class="player-notify__body">
                    <strong>{{ $req['session_type'] }} · {{ $req['status_label'] }}</strong>
                    <span>{{ $req['when'] }} · {{ $req['location'] }}</span>
                    <em>{{ $req['coach'] ?? $req['role_label'] }}</em>
                  </span>
                </a>
              @endforeach
            </div>

            <p class="player-notify__note">Manage requests below, or browse open sessions anytime.</p>
          </div>
        </div>
      </div>

      <div class="grid grid-cols-1 lg:grid-cols-[1fr_auto] gap-8 lg:gap-12 items-end">
        <div>
          <span class="hero-fade-target inline-flex items-center px-4 py-2 rounded-full bg-brand-red text-white text-[11px] font-semibold uppercase tracking-[0.08em] mb-5 shadow-[0_4px_14px_rgba(218,2,12,0.35)]" style="--hero-delay:80ms">Player Dashboard</span>
          <h1 class="hero-fade-target text-4xl sm:text-[2.75rem] lg:text-[3.25rem] font-medium text-white tracking-[-0.02em] leading-[1.05] mb-4 max-w-xl" style="--hero-delay:140ms">Train with purpose.<br>Track your progress.</h1>
          <p class="hero-fade-target text-[14px] sm:text-[15px] text-zinc-300 leading-[1.7] font-light max-w-lg" style="--hero-delay:200ms">Coach reports, skill tracking, and smart session alerts — everything you need to keep improving between sessions.</p>
        </div>

        @php $photoUrl = $user->photoUrl(); @endphp
        <div class="hero-fade-target player-profile-card flex items-center gap-4 px-5 py-4 lg:min-w-[320px]" style="--hero-delay:260ms" data-player-photo>
          {{-- Tap the circle: phones offer "Take Photo" or the photo library. --}}
          <form method="POST" action="{{ route('account.photo.update') }}" enctype="multipart/form-data" class="relative shrink-0" data-player-photo-form>
            @csrf
            <label class="player-avatar" title="{{ $photoUrl ? 'Change photo' : 'Add a photo' }}">
              <input type="file" name="photo" accept="image/*" class="sr-only" data-player-photo-input aria-label="{{ $photoUrl ? 'Change player photo' : 'Add a player photo' }}">
              <span class="player-avatar__circle" data-player-photo-circle data-initials="{{ $initials }}" data-name="{{ $user->name }}">
                @if ($photoUrl)
                  <img src="{{ $photoUrl }}" alt="{{ $user->name }}" data-player-photo-img>
                @else
                  <span data-player-photo-initials>{{ $initials }}</span>
                @endif
              </span>
              <span class="player-avatar__badge" aria-hidden="true">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M14.5 4h-5L7 7H4a2 2 0 0 0-2 2v9a2 2 0 0 0 2 2h16a2 2 0 0 0 2-2V9a2 2 0 0 0-2-2h-3l-2.5-3z"/><circle cx="12" cy="13" r="3"/></svg>
              </span>
            </label>
            <noscript><button type="submit" class="player-avatar__noscript">Upload</button></noscript>
          </form>
          <div class="min-w-0">
            <p class="text-[17px] font-semibold text-white leading-tight">{{ $user->name }}</p>
            <p class="text-[13px] text-zinc-300 mt-1">Athlete{{ $user->sport ? ' · '.$user->sport : '' }}</p>
            <p class="text-[12px] text-zinc-400 mt-0.5 break-all">{{ $user->email }}</p>
            <div class="player-avatar__actions">
              <button type="button" class="player-avatar__link" data-player-photo-pick>{{ $photoUrl ? 'Change photo' : 'Add a photo' }}</button>
              <form method="POST" action="{{ route('account.photo.destroy') }}" data-player-photo-remove-form @if(! $photoUrl) hidden @endif>
                @csrf
                @method('DELETE')
                <button type="submit" class="player-avatar__link player-avatar__link--muted">Remove</button>
              </form>
            </div>
            @php $photoError = $errors->first('photo'); @endphp
            <p class="player-avatar__status {{ $photoError ? 'is-error' : '' }}" data-player-photo-status role="status" aria-live="polite" @if(! $photoError) hidden @endif>{{ $photoError }}</p>
          </div>
        </div>
      </div>
    </div>
  </section>

  {{-- Stats overlapping hero --}}
  <div class="relative max-w-[1220px] mx-auto px-6 sm:px-8 lg:px-12 xl:px-16 -mt-16 lg:-mt-20 mb-10 lg:mb-12 z-10">
    <div class="grid grid-cols-1 sm:grid-cols-2 xl:grid-cols-4 gap-4 lg:gap-5 motion-section">
      <div class="player-stat-card is-featured motion-item motion-soft-up">
        <div class="flex items-start justify-between gap-3 mb-2">
          <div class="player-stat-icon">
            <svg class="w-[16px] h-[16px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 20V10"/><path d="M18 20V4"/><path d="M6 20v-4"/></svg>
          </div>
          @if ($progressTone === 'green')
            <span class="player-status-pill player-status-pill--green">{{ $progressNote }}</span>
          @elseif ($progressTone === 'amber')
            <span class="player-status-pill player-status-pill--amber">{{ $progressNote }}</span>
          @else
            <span class="player-status-pill player-status-pill--zinc">{{ $progressNote }}</span>
          @endif
        </div>
        <p class="player-stat-label">Overall progress</p>
        <p class="player-stat-value player-stat-value--text text-white">{{ $progressLabel }}</p>
      </div>

      <div class="player-stat-card motion-item motion-soft-up" style="--motion-delay:80ms">
        <div class="player-stat-icon mb-2">
          <svg class="w-[16px] h-[16px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="4" width="18" height="18" rx="2"/><path d="M16 2v4M8 2v4M3 10h18"/></svg>
        </div>
        <p class="player-stat-label">Sessions completed</p>
        <p class="player-stat-value">{{ $completedCount }}</p>
        <p class="player-stat-note">{{ $completedThisMonth }} this month</p>
      </div>

      <div class="player-stat-card motion-item motion-soft-up" style="--motion-delay:160ms">
        <div class="player-stat-icon mb-2">
          <svg class="w-[16px] h-[16px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><circle cx="12" cy="12" r="10"/><circle cx="12" cy="12" r="3"/></svg>
        </div>
        <p class="player-stat-label">Current priority</p>
        <p class="player-stat-value player-stat-value--text" title="{{ $focusLabel }}">{{ $focusLabel }}</p>
        <p class="player-stat-note">{{ $nextBooking?->coach?->display_name ? 'Next with '.$nextBooking->coach->display_name : ($latestPast?->coach?->display_name ? 'From '.$latestPast->coach->display_name : 'Book a session') }}</p>
      </div>

      <div class="player-stat-card motion-item motion-soft-up" style="--motion-delay:240ms">
        <div class="player-stat-icon mb-2">
          <svg class="w-[16px] h-[16px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/></svg>
        </div>
        <p class="player-stat-label">Open requests</p>
        <p class="player-stat-value">{{ $openRequestCount }}</p>
        <p class="player-stat-note">{{ $activeRequestCount }} active · {{ $upcomingBookings->count() }} booked</p>
      </div>
    </div>
  </div>

  <div class="max-w-[1220px] mx-auto px-6 sm:px-8 lg:px-12 xl:px-16 pb-14 lg:pb-16">
    @if (($membership['active'] ?? false) && ! $user->wantsTexts())
      <a href="#text-alerts" class="player-text-prompt mb-6 lg:mb-7" data-text-prompt>
        <span class="player-text-prompt__icon" aria-hidden="true">
          <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="6" y="2" width="12" height="20" rx="2"/><path d="M11 18h2"/></svg>
        </span>
        <span>
          <strong>{{ $user->smsNumber() ? 'Turn on text alerts' : 'Add your mobile number for text alerts' }}</strong>
          <span class="block">Booking confirmations, a reminder 24 hours before each session, and cancellations or changes, straight to your phone.</span>
        </span>
      </a>
    @endif
    <div class="grid grid-cols-1 xl:grid-cols-[minmax(0,1fr)_340px] gap-6 lg:gap-7">
      {{-- Main column --}}
      <div class="space-y-6 lg:space-y-7">
        {{-- Latest session focus --}}
        <article class="player-panel motion-item motion-soft-up">
          <div class="player-panel-head">
            <div class="flex items-center gap-3.5">
              @php
                $focusCoach = $nextBooking?->coach ?? $latestPast?->coach;
                $focusCoachName = $focusCoach?->display_name ?? 'No session yet';
                $focusInitials = collect(preg_split('/\s+/', trim($focusCoach?->display_name ?? 'CN')) ?: [])
                  ->map(fn ($p) => strtoupper(substr($p, 0, 1)))->take(2)->implode('') ?: 'CN';
                $focusIsUpcoming = (bool) $nextBooking;
              @endphp
              <div class="w-12 h-12 rounded-full bg-[#191615] text-white grid place-items-center text-sm font-bold ring-2 ring-brand-red/20">{{ $focusInitials }}</div>
              <div>
                <p class="player-section-kicker">{{ $focusIsUpcoming ? 'Next focus' : 'Latest session' }}</p>
                <h2 class="player-panel-title">{{ $focusCoachName }}@if(! $focusIsUpcoming && $latestPast) · {{ $latestPast->session_date?->format('F j') }}@endif</h2>
              </div>
            </div>
            <span class="inline-flex items-center px-3 py-1.5 rounded-full {{ $focusIsUpcoming ? 'bg-emerald-500/15 text-emerald-300' : (($nextBooking || $latestPast) ? 'bg-white/10 text-zinc-300' : 'bg-brand-red/15 text-brand-red') }} text-[10px] font-bold uppercase tracking-[0.08em] shrink-0">
              {{ $focusIsUpcoming ? 'Upcoming' : (($nextBooking || $latestPast) ? 'Complete' : 'Get started') }}
            </span>
          </div>

          <div class="player-focus-box mb-5">
            <p class="text-[11px] uppercase tracking-[0.08em] text-brand-red font-bold mb-1.5">Focus of the week</p>
            <p class="text-[13px] text-white leading-[1.55] font-medium">
              @if ($focusLabel && $focusLabel !== 'Training' && $focusLabel !== 'No priority yet')
                Keep building on {{ strtolower($focusLabel) }} in your next sessions.
              @else
                Book or complete a session to unlock personalized coach focus notes.
              @endif
            </p>
          </div>

          <div class="player-feedback-grid">
            <div class="player-feedback-card is-positive">
              <p class="text-[12px] font-bold text-emerald-300 uppercase tracking-[0.06em] mb-2">Upcoming</p>
              <p class="text-[13px] text-zinc-400 leading-[1.65] font-light">
                @if ($nextBooking)
                  {{ $nextBooking->session_type }} · {{ $nextBooking->whenLabel() }}
                  @if ($nextBooking->location) at {{ $nextBooking->location->name }} @endif
                @else
                  No upcoming bookings yet. Request a coach to get on the field.
                @endif
              </p>
            </div>
            <div class="player-feedback-card is-focus">
              <p class="text-[12px] font-bold text-amber-300 uppercase tracking-[0.06em] mb-2">Location</p>
              <p class="text-[13px] text-zinc-400 leading-[1.65] font-light">
                {{ ($nextBooking ?? $latestPast)?->location?->name ?? 'Choose your area when you request a coach' }}
              </p>
            </div>
          </div>
        </article>

        {{-- My upcoming bookings --}}
        <article id="my-bookings" class="player-panel motion-item motion-soft-up" style="--motion-delay:40ms">
          <div class="player-panel-head !mb-4">
            <div>
              <p class="player-section-kicker">Bookings</p>
              <h2 class="player-panel-title">My upcoming bookings</h2>
            </div>
          </div>
          <div class="space-y-3" data-player-bookings>
            @forelse ($upcomingCards ?? collect($upcomingBookings)->map(fn ($b) => collect([$b])) as $card)
              @php
                $booking = $card->first();
              @endphp
              @if ($card->count() > 1)
              @php
                // Brothers and sisters on the same group session: one card, each child can still be cancelled.
                $money = fn ($v) => '$'.(fmod((float) $v, 1.0) == 0.0 ? number_format((float) $v, 0) : number_format((float) $v, 2));
                $familyNames = $card->map(fn ($b) => $b->displayName())->values();
                $familyAmounts = $card->map(fn ($b) => $b->amountForCoach())->values();
                $familyPay = $booking->coachContact();
              @endphp
              <div class="player-req-card player-req-card--family" data-booking-card data-family-card>
                <div class="player-req-card__main">
                  <div class="player-req-card__top">
                    <span class="player-req-badge player-req-badge--hosted" data-booking-status>Group · {{ $card->count() }} players</span>
                  </div>
                  <p class="player-req-card__title">{{ $booking->session_type ?? 'Group session' }}</p>
                  <dl class="player-family-facts">
                    <div><dt>Date</dt><dd>{{ $booking->whenLabel() }}</dd></div>
                    <div><dt>Location</dt><dd>{{ $booking->location?->label() ?? 'Field TBD' }}@if ($booking->location) · <a href="{{ $booking->location->directionsUrl() }}" target="_blank" rel="noopener" class="player-directions">Directions</a>@endif</dd></div>
                    <div><dt>Coach</dt><dd>{{ $booking->coach?->display_name ?? 'Coach' }}</dd></div>
                    <div><dt>Players</dt><dd data-family-players>{{ $familyNames->count() > 1 ? $familyNames->slice(0, -1)->implode(', ').' and '.$familyNames->last() : $familyNames->first() }}</dd></div>
                    <div><dt>Price</dt><dd data-family-price>
                      @if ($familyAmounts->unique()->count() === 1)
                        {{ $money($familyAmounts->first()) }} per player
                      @else
                        {{ $card->map(fn ($b) => $b->displayName().' '.$money($b->amountForCoach()))->implode(' · ') }}
                      @endif
                    </dd></div>
                    <div class="player-family-facts__total"><dt>Total to pay your coach</dt><dd data-family-total>{{ $money($familyAmounts->sum()) }}</dd></div>
                  </dl>
                  @if ($card->contains(fn ($b) => $b->status === 'pending'))
                    <p class="player-req-card__sub">Waiting for the coach to confirm</p>
                  @endif
                  @if ($familyPay)
                    <details class="player-pay">
                      <summary>Pay your coach</summary>
                      <p class="player-req-card__sub">You pay {{ $familyPay['name'] }} directly. They also handle cancellations and refunds for session payments.</p>
                      @include('partials.message-coach', ['contact' => $familyPay])
                    </details>
                  @endif
                  <ul class="player-family-players">
                    @foreach ($card as $child)
                      <li data-booking-player data-name="{{ $child->displayName() }}" data-amount="{{ $child->amountForCoach() }}">
                        <span class="player-family-players__name">{{ $child->displayName() }}</span>
                        @if (! $child->athleteCancelBlockReason(auth()->user()))
                          <button
                            type="button"
                            class="player-req-cancel"
                            data-cancel-booking
                            data-reference="{{ $child->reference }}"
                            data-player-name="{{ $child->displayName() }}"
                            data-fee="{{ $child->fee_status === 'paid' ? number_format((float) $child->platform_fee_amount, 2) : '' }}"
                          >Cancel {{ $child->displayName() }}</button>
                        @endif
                      </li>
                    @endforeach
                  </ul>
                </div>
              </div>
              @else
              <div class="player-req-card" data-booking-card>
                <div class="player-req-card__main">
                  <div class="player-req-card__top">
                    <span class="player-req-badge player-req-badge--{{ $booking->group_session_id ? 'hosted' : 'open' }}" data-booking-status>
                      {{ $booking->group_session_id ? 'Group' : '1-on-1' }}
                    </span>
                  </div>
                  <p class="player-req-card__title">{{ $booking->session_type ?? 'Session' }}@if($booking->athlete_name && $booking->athlete_name !== auth()->user()->name) · {{ $booking->athlete_name }}@endif</p>
                  <p class="player-req-card__meta">{{ $booking->whenLabel() }} · {{ $booking->location?->label() ?? 'Field TBD' }}@if ($booking->location) · <a href="{{ $booking->location->directionsUrl() }}" target="_blank" rel="noopener" class="player-directions">Directions</a>@endif</p>
                  <p class="player-req-card__sub">{{ $booking->coach?->display_name ?? 'Coach' }}@if ($booking->status === 'pending') · Waiting for the coach to confirm @endif</p>
                  @if ($payContact = $booking->coachContact())
                    <details class="player-pay">
                      <summary>Pay your coach{{ (float) $booking->coach_payout_amount > 0 ? ' · $'.number_format((float) $booking->coach_payout_amount, 0) : '' }}</summary>
                      <p class="player-req-card__sub">You pay {{ $payContact['name'] }} directly. They also handle cancellations and refunds for session payments.</p>
                      @include('partials.message-coach', ['contact' => $payContact])
                    </details>
                  @endif
                </div>
                @if (! $booking->athleteCancelBlockReason(auth()->user()))
                  <button
                    type="button"
                    class="player-req-cancel"
                    data-cancel-booking
                    data-reference="{{ $booking->reference }}"
                    data-fee="{{ $booking->fee_status === 'paid' ? number_format((float) $booking->platform_fee_amount, 2) : '' }}"
                  >Cancel</button>
                @endif
              </div>
              @endif
            @empty
              <div class="player-req-empty">
                <p class="text-[14px] font-semibold text-white">No upcoming bookings</p>
                <p class="text-[13px] text-zinc-400 mt-1">Book a coach or join an open group session to see it here.</p>
              </div>
            @endforelse
          </div>
        </article>

        {{-- My coach requests --}}
        <article id="my-requests" class="player-panel motion-item motion-soft-up" style="--motion-delay:60ms" data-player-requests>
          <div class="player-panel-head !mb-0 !pb-0 !border-0">
            {{-- Closed by default to keep the dashboard short; the arrow opens the list. --}}
            <button type="button" class="player-collapse" aria-expanded="false" aria-controls="my-requests-body" data-collapse>
              <span>
                <span class="player-section-kicker">Your requests</span>
                <span class="player-panel-title">My coach requests <span class="player-collapse__count">({{ count($sessionRequests) }})</span></span>
              </span>
              <svg class="player-collapse__caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </button>
            <a href="{{ route('request-session') }}" class="player-req-cta">+ New request</a>
          </div>
          <div id="my-requests-body" class="player-collapse__body" hidden>

          <div class="player-req-list" data-request-list>
            @forelse ($sessionRequests as $req)
              <div
                class="player-req-card"
                data-request-card
                data-reference="{{ $req['reference'] }}"
                data-status="{{ $req['status'] }}"
              >
                <div class="player-req-card__main">
                  <div class="player-req-card__top">
                    <span class="player-req-badge player-req-badge--{{ $req['status_tone'] }}" data-request-status>
                      {{ $req['status_label'] }}
                    </span>
                    <span class="player-req-ref">{{ $req['reference'] }}</span>
                  </div>
                  <p class="player-req-card__title">{{ $req['session_type'] }}</p>
                  <p class="player-req-card__meta">
                    {{ $req['when'] }} · {{ $req['location'] }}
                  </p>
                  <p class="player-req-card__sub">
                    {{ $req['role_label'] }}
                    @if (! empty($req['waiting_label']))
                      · {{ $req['waiting_label'] }}
                    @elseif ($req['coach'])
                      · Hosted by {{ $req['coach'] }}
                    @elseif ($req['status'] === 'open')
                      · Waiting for a coach
                    @endif
                    · {{ $req['players_count'] }} {{ $req['players_count'] === 1 ? 'player' : 'players' }}
                  </p>
                  @if (! empty($req['price_label']))
                    <p class="player-req-card__sub">{{ $req['price_label'] }}</p>
                  @endif
                  @if (! empty($req['coach_contact']))
                    @if (($req['place_status'] ?? '') !== 'confirmed')
                      <p class="player-req-card__sub">Contact your coach to arrange payment. They’ll confirm your place once your deposit is received.</p>
                    @endif
                    @include('partials.message-coach', ['contact' => $req['coach_contact']])
                  @endif
                </div>
                <div class="player-req-card__actions">
                  @if (! empty($req['can_leave']))
                    <button
                      type="button"
                      class="player-req-cancel"
                      data-leave-request
                      data-reference="{{ $req['reference'] }}"
                    >
                      Leave
                    </button>
                  @endif
                  @if ($req['can_cancel'])
                    <button
                      type="button"
                      class="player-req-cancel"
                      data-cancel-request
                      data-reference="{{ $req['reference'] }}"
                    >
                      Cancel
                    </button>
                  @endif
                  <span class="player-req-posted">{{ $req['posted'] }}</span>
                </div>
              </div>
            @empty
              <div class="player-req-empty" data-request-empty>
                <p class="text-[14px] font-semibold text-white">No coach requests yet</p>
                <p class="text-[13px] text-zinc-400 mt-1">Request a coach for a private or group session. It will show up here with live status.</p>
                <a href="{{ route('request-session') }}" class="player-req-cta mt-4 inline-flex">Request a Coach</a>
              </div>
            @endforelse
          </div>
          </div>
        </article>

        {{-- Group sessions joined --}}
        <article id="my-groups" class="player-panel motion-item motion-soft-up" style="--motion-delay:80ms">
          <div class="player-panel-head !mb-0 !pb-0 !border-0">
            <button type="button" class="player-collapse" aria-expanded="false" aria-controls="my-groups-body" data-collapse>
              <span>
                <span class="player-section-kicker">Groups</span>
                <span class="player-panel-title">Group sessions I’ve joined <span class="player-collapse__count">({{ collect($groupJoinedBookings ?? [])->groupBy('group_session_id')->count() + count($pendingGroupJoins ?? []) }})</span></span>
              </span>
              <svg class="player-collapse__caret" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </button>
          </div>
          <div id="my-groups-body" class="player-collapse__body space-y-3" hidden>
            @forelse ($pendingGroupJoins ?? [] as $join)
              <div class="player-req-card">
                <div class="player-req-card__main">
                  <div class="player-req-card__top">
                    <span class="player-req-badge player-req-badge--open">Pending</span>
                  </div>
                  <p class="player-req-card__title">{{ $join->groupSession?->session_type ?? 'Group session' }}</p>
                  <p class="player-req-card__meta">
                    {{ $join->groupSession?->session_date?->format('D, M j') }}
                    {{ $join->groupSession?->timeLabel() }}
                    · {{ $join->groupSession?->location?->name ?? 'Field TBD' }}
                  </p>
                  <p class="player-req-card__sub">Waiting for {{ $join->groupSession?->coach?->display_name ?? 'coach' }} to confirm</p>
                </div>
              </div>
            @empty
            @endforelse

            {{-- One row per group session, listing every child booked on it. --}}
            @forelse (collect($groupJoinedBookings ?? [])->groupBy('group_session_id') as $groupBookings)
              @php($booking = $groupBookings->first())
              <div class="player-req-card">
                <div class="player-req-card__main">
                  <div class="player-req-card__top">
                    @if ($booking->isUpcoming())
                      <span class="player-req-badge player-req-badge--hosted">Joined</span>
                    @else
                      <span class="player-req-badge player-req-badge--zinc">Completed</span>
                    @endif
                  </div>
                  <p class="player-req-card__title">{{ $booking->session_type ?? 'Group session' }}</p>
                  <p class="player-req-card__meta">{{ $booking->whenLabel() }} · {{ $booking->location?->label() ?? 'Field TBD' }}@if ($booking->location) · <a href="{{ $booking->location->directionsUrl() }}" target="_blank" rel="noopener" class="player-directions">Directions</a>@endif</p>
                  <p class="player-req-card__sub">
                    {{ $booking->coach?->display_name ?? 'Coach' }}
                    @if($booking->groupSession?->age_range) · {{ $booking->groupSession->age_range }}@endif
                    · {{ $groupBookings->pluck('athlete_name')->filter()->implode(', ') }}
                  </p>
                </div>
              </div>
            @empty
              @if (($pendingGroupJoins ?? collect())->isEmpty())
                <div class="player-req-empty">
                  <p class="text-[14px] font-semibold text-white">No group sessions yet</p>
                  <p class="text-[13px] text-zinc-400 mt-1">When you join an open group, it will show up here.</p>
                </div>
              @endif
            @endforelse
          </div>
        </article>

        {{-- Skills --}}
        <article class="player-panel motion-item motion-soft-up" style="--motion-delay:100ms">
          <div class="player-panel-head !mb-4 !pb-0 !border-0">
            <div>
              <p class="player-section-kicker">Development profile</p>
              <h2 class="player-panel-title">Skill progress</h2>
            </div>
            @if (! empty($skillUpdatedAt))
              <span class="text-[12px] text-zinc-400 font-medium">Updated {{ $skillUpdatedAt }}</span>
            @endif
          </div>

          @if (! ($memberAccess ?? true))
            <div class="player-locked">
              <p class="player-locked__title">Members feature</p>
              <p class="player-locked__text">Skill progress from your coach’s reports is part of the Family Membership.</p>
              <a href="#membership" class="player-req-cta mt-3 inline-flex">See Family Membership</a>
            </div>
          @elseif (! empty($skillProgress))
            <div class="space-y-3 pt-2">
              @foreach ($skillProgress as $item)
                <div class="player-skill-row">
                  <span class="text-[13px] font-semibold text-zinc-100">{{ $item['skill'] }}</span>
                  <div class="player-skill-status">
                    <span class="player-skill-dot player-skill-dot--{{ $item['tone'] }}" aria-hidden="true"></span>
                    <span class="player-skill-label player-skill-label--{{ $item['tone'] }}">{{ $item['label'] }}</span>
                  </div>
                </div>
              @endforeach
            </div>
            <div class="player-skill-legend">
              <span><i class="player-skill-dot player-skill-dot--green"></i> Strong</span>
              <span><i class="player-skill-dot player-skill-dot--yellow"></i> Developing</span>
              <span><i class="player-skill-dot player-skill-dot--red"></i> Needs work</span>
            </div>
          @else
            <div class="pt-1">
              <p class="text-[14px] font-semibold text-white">No skill profile yet</p>
              <p class="text-[13px] text-zinc-400 mt-1.5 leading-[1.65]">
                After you complete sessions and your coach shares a report, your development skills will appear here.
              </p>
              <a href="{{ route('request-session') }}" class="player-req-cta mt-4 inline-flex">Request a Coach</a>
            </div>
          @endif
        </article>

        {{-- Sessions --}}
        <article id="recent-sessions" class="player-panel motion-item motion-soft-up" style="--motion-delay:180ms">
          <div class="player-panel-head !mb-3 !pb-0 !border-0">
            <div>
              <p class="player-section-kicker">Training history</p>
              <h2 class="player-panel-title">Recent sessions</h2>
            </div>
          </div>

          <div class="player-history-legend">
            <span><i class="player-history-dot is-upcoming"></i> Upcoming</span>
            <span><i class="player-history-dot is-done"></i> Completed</span>
          </div>
          {{-- Chronological; ~6 rows visible, scroll for more. Opens at the latest completed session. --}}
          {{-- data-lenis-prevent: the mouse wheel scrolls this list, not the page behind it. --}}
          <div class="player-history" data-player-history data-lenis-prevent tabindex="0" aria-label="Training history">
            @forelse ($trainingHistory ?? [] as $row)
              @php($b = $row['booking'])
              @php($meta = ($b->location?->name ?? 'Training').' · '.($b->coach?->display_name ?? 'Coach'))
              @if ($row['upcoming'])
                <div class="player-history-item is-upcoming" data-history-upcoming>
                  <div>
                    <p class="player-history-title">{{ $b->session_type ?? 'Session' }}</p>
                    <p class="player-history-meta">{{ $meta }} · {{ $b->whenLabel() }}</p>
                  </div>
                  <span class="player-history-tag">Upcoming</span>
                </div>
              @elseif ($row['report'] && ! ($memberAccess ?? true))
                <a href="#membership" class="player-history-item is-done has-report" data-reports-open>
                  <div>
                    <p class="player-history-title">{{ $b->session_type ?? 'Session' }}</p>
                    <p class="player-history-meta">{{ $meta }} · {{ $b->session_date?->format('M j') }}</p>
                  </div>
                  <span class="player-history-tag">Report · members</span>
                </a>
              @elseif ($row['report'])
                <details class="player-history-item is-done has-report">
                  <summary>
                    <div>
                      <p class="player-history-title">{{ $b->session_type ?? 'Session' }}</p>
                      <p class="player-history-meta">{{ $meta }} · {{ $b->session_date?->format('M j') }}</p>
                    </div>
                    <span class="player-history-tag">View report</span>
                  </summary>
                  <div class="player-report-body">
                    <p><strong>Focus of the week</strong><br>{{ $row['report']['focus'] }}</p>
                    <p><strong>What went well</strong><br>{{ $row['report']['went_well'] }}</p>
                    <p><strong>Needs work</strong><br>{{ $row['report']['needs_work'] }}</p>
                    <p><strong>Home training plan</strong><br>{!! nl2br(e($row['report']['home_plan'])) !!}</p>
                  </div>
                </details>
              @else
                <div class="player-history-item is-done">
                  <div>
                    <p class="player-history-title">{{ $b->session_type ?? 'Session' }}</p>
                    <p class="player-history-meta">{{ $meta }} · {{ $b->session_date?->format('M j') }}</p>
                  </div>
                  <span class="player-history-tag">No report yet</span>
                </div>
              @endif
            @empty
              <div class="player-history-item is-done">
                <div>
                  <p class="player-history-title">No sessions yet</p>
                  <p class="player-history-meta">Completed and upcoming sessions will appear here</p>
                </div>
              </div>
            @endforelse
          </div>
        </article>
      </div>

      {{-- Sidebar --}}
      <aside class="space-y-6 lg:space-y-7">
        {{-- Family membership --}}
        @php($ms = ($membership ?? []) + ['active' => false, 'complimentary' => false, 'trial' => false, 'trial_ends_at' => null, 'price' => 10, 'ends_at' => null, 'cancelling' => false])
        <article id="membership" class="player-panel motion-item motion-soft-up {{ $ms['active'] ? '' : 'player-panel--accent' }}">
          <p class="player-section-kicker">Membership</p>
          @if ($ms['trial'])
            <h2 class="player-panel-title mb-2">Free trial · Family Member</h2>
            <p class="text-[13px] text-zinc-400 leading-[1.65] font-light mb-2" data-membership-trial>
              Your free trial includes the full Family membership: Open Group Sessions, coach reports, text alerts and training alerts are on, with nothing to pay.
            </p>
            <p class="text-[13px] text-white font-semibold mb-2">Free until {{ $ms['trial_ends_at'] }}</p>
            <p class="text-[12px] text-zinc-500 mb-0">After that you can keep these for ${{ number_format($ms['price'], 0) }}/month, or carry on with the free account. Booking a coach and requesting a coach stay free for everyone.</p>
          @elseif ($ms['complimentary'])
            <h2 class="player-panel-title mb-2">Family Member</h2>
            <p class="text-[13px] text-zinc-400 leading-[1.65] font-light mb-0" data-membership-complimentary>
              Complimentary membership: Open Group Sessions, coach reports, text alerts and training alerts are on, with nothing to pay.
            </p>
          @elseif ($ms['active'])
            <h2 class="player-panel-title mb-2">Family Member</h2>
            <p class="text-[13px] text-zinc-400 leading-[1.65] font-light mb-3">
              Open Group Sessions, coach reports, text alerts and training alerts are on.
              @if ($ms['cancelling'])
                Canceled: no more charges, and your access ends {{ $ms['ends_at'] ?? 'at the end of this period' }}.
              @elseif ($ms['ends_at'])
                ${{ number_format($ms['price'], 0) }} per month, renewing automatically until you cancel. Next billing date: {{ $ms['ends_at'] }}.
              @endif
            </p>
            @unless ($ms['cancelling'])
              <p class="text-[12px] text-zinc-500 mb-3">If you cancel, future charges stop and you keep access until {{ $ms['ends_at'] ?? 'the end of this period' }}.</p>
            @endunless
            <form method="POST" action="{{ route('subscription.update') }}">
              @csrf
              <input type="hidden" name="cancel" value="{{ $ms['cancelling'] ? 0 : 1 }}">
              <button type="submit" class="player-req-cancel" @unless($ms['cancelling']) onclick="return confirm('Cancel your Family membership? Benefits continue until {{ $ms['ends_at'] ?? 'the end of this period' }}.')" @endunless>
                {{ $ms['cancelling'] ? 'Keep my membership' : 'Cancel membership' }}
              </button>
            </form>
          @else
            <h2 class="player-panel-title mb-2">Family Membership · ${{ number_format($ms['price'], 0) }}/mo</h2>
            <ul class="player-membership-perks">
              <li>Book Open Group Sessions near you</li>
              <li>Instant email &amp; text alerts when families request group sessions in your area</li>
              <li>Coach development reports &amp; skill progress</li>
              <li>Text alerts for bookings, reminders &amp; changes</li>
            </ul>
            @include('partials.membership-terms')
            <form method="POST" action="{{ route('subscription.checkout') }}">
              @csrf
              <button type="submit" class="player-req-cta player-req-cta--block">Become a member</button>
            </form>
            <p class="text-[12px] text-zinc-500 mt-2">Booking a coach, requesting a coach and joining requested sessions are free for everyone.</p>
          @endif
        </article>

        {{-- Text alerts (Family members) --}}
        @php($textErrors = $errors->getBag('textAlerts'))
        <article id="text-alerts" class="player-panel motion-item motion-soft-up">
          <p class="player-section-kicker">Text alerts</p>
          @if ($membership['active'] ?? false)
            <h2 class="player-panel-title mb-2">{{ $user->wantsTexts() ? 'Texts are on' : 'Get booking texts' }}</h2>
            <p class="text-[13px] text-zinc-400 leading-[1.65] font-light mb-3">
              Booking confirmations, a reminder 24 hours before each session, and cancellations or changes. Emails keep coming either way.
            </p>
            <form method="POST" action="{{ route('text-alerts.update') }}" class="space-y-3" data-text-alerts-form>
              @csrf
              <label class="block">
                <span class="block text-[12px] font-semibold text-zinc-300 mb-1.5">Mobile number</span>
                <input type="tel" name="phone" class="player-ai-input" autocomplete="tel" inputmode="tel" maxlength="30"
                  value="{{ old('phone', $user->phone) }}" placeholder="(951) 555-0123" aria-describedby="textAlertsHelp">
              </label>
              @if ($textErrors->has('phone'))
                <p class="text-[12px] text-red-400" role="alert">{{ $textErrors->first('phone') }}</p>
              @endif
              <label class="player-text-consent">
                <input type="checkbox" name="sms_opt_in" value="1" @checked(old('sms_opt_in', $user->sms_opt_in))>
                <span id="textAlertsHelp">Text me about my CoachNear bookings and new requested sessions in my area. Message frequency varies. Msg &amp; data rates may apply. Reply HELP for help, STOP to opt out. Consent isn't required to book.</span>
              </label>
              @if ($textErrors->has('sms_opt_in'))
                <p class="text-[12px] text-red-400" role="alert">{{ $textErrors->first('sms_opt_in') }}</p>
              @endif
              <button type="submit" class="player-req-cta player-req-cta--block">Save text settings</button>
            </form>
          @else
            <h2 class="player-panel-title mb-2">Texts for members</h2>
            <p class="text-[13px] text-zinc-400 leading-[1.65] font-light mb-3">
              Family members can get booking confirmations, 24-hour reminders and cancellations or changes by text. You'll keep getting every update by email.
            </p>
            <a href="#membership" class="player-req-cta inline-flex">See Family Membership</a>
          @endif
        </article>

        {{-- Training alerts: member benefit, new requested sessions in their area --}}
        @php($alertErrors = $errors->getBag('requestAlerts'))
        <article id="training-alerts" class="player-panel motion-item motion-soft-up">
          <p class="player-section-kicker">Training alerts</p>
          <h2 class="player-panel-title mb-2">Get notified first</h2>
          <p class="text-[13px] text-zinc-400 leading-[1.65] font-light mb-3">
            Never miss a training opportunity.
            @if ($membership['active'] ?? false)
              We’ll email you{{ $user->wantsTexts() ? ' and text you' : '' }} the moment a family requests a group session in your area.
            @else
              Members get an instant email and text when a family requests a group session in their area. Anyone can still see and join requested sessions on Training Near You.
            @endif
          </p>
          <form method="POST" action="{{ route('request-alerts.update') }}" class="space-y-3" data-request-alerts-form>
            @csrf
            <label class="block">
              <span class="block text-[12px] font-semibold text-zinc-300 mb-1.5">Your area</span>
              <select name="preferred_town_id" class="player-ai-input">
                <option value="">Choose your area</option>
                @foreach ($towns ?? [] as $alertTown)
                  <option value="{{ $alertTown->id }}" @selected((int) old('preferred_town_id', $user->preferred_town_id) === (int) $alertTown->id)>{{ $alertTown->name }}</option>
                @endforeach
              </select>
            </label>
            @if ($alertErrors->has('preferred_town_id'))
              <p class="text-[12px] text-red-400" role="alert">{{ $alertErrors->first('preferred_town_id') }}</p>
            @endif
            @if ($membership['active'] ?? false)
              <label class="player-text-consent">
                <input type="hidden" name="request_alerts" value="0">
                <input type="checkbox" name="request_alerts" value="1" @checked(old('request_alerts', $user->request_alerts ?? true))>
                <span>Email me{{ $user->wantsTexts() ? ' and text me' : '' }} about new requested group sessions in my area.@unless ($user->wantsTexts()) Turn on text alerts above to get these by text too.@endunless</span>
              </label>
              <button type="submit" class="player-req-cta player-req-cta--block">Save training alerts</button>
            @else
              <input type="hidden" name="request_alerts" value="{{ $user->request_alerts ? 1 : 0 }}">
              <button type="submit" class="player-req-cta player-req-cta--block">Save my area</button>
              <a href="#membership" class="block text-center text-[13px] font-semibold text-brand-red mt-1 hover:underline">Become a member to get alerts</a>
            @endif
          </form>
        </article>

        {{-- Quick action --}}
        <article class="player-panel player-panel--accent motion-item motion-soft-up">
          <p class="player-section-kicker">Book next</p>
          <h2 class="player-panel-title mb-2">Need another session?</h2>
          <p class="text-[13px] text-zinc-400 leading-[1.65] font-light mb-4">
            Request a coach or join an open group. Track everything under My coach requests.
          </p>
          <a href="{{ route('request-session') }}" class="player-req-cta player-req-cta--block">Request a Coach</a>
          @if ($openRequestCount > 0)
            <a href="#my-requests" class="block text-center text-[13px] font-semibold text-brand-red mt-3 hover:underline">
              View {{ $openRequestCount }} open request{{ $openRequestCount === 1 ? '' : 's' }}
            </a>
          @endif
        </article>

        {{-- Focus of the week --}}
        <article class="player-panel motion-item motion-soft-up" style="--motion-delay:40ms">
          <p class="player-section-kicker">This week</p>
          <h2 class="player-panel-title mb-2">Focus of the Week</h2>
          <p class="text-[13px] text-zinc-400 leading-[1.65] font-light">
            @if ($focusLabel && $focusLabel !== 'Training' && $focusLabel !== 'No priority yet')
              Priority from your schedule: {{ $focusLabel }}.
            @else
              Complete a session to unlock a personalized focus of the week.
            @endif
          </p>
        </article>

        {{-- Coach reports: the whole box opens the reports pop-up, with or without reports. --}}
        @php($reportsFallback = ($memberAccess ?? true) ? '#recent-sessions' : '#membership')
        <article class="player-panel player-panel--clickable motion-item motion-soft-up" style="--motion-delay:80ms" id="coach-notes" data-reports-panel>
          <p class="player-section-kicker">From your coach</p>
          <h2 class="player-panel-title mb-2">Coach Reports</h2>
          @if (! ($memberAccess ?? true))
            <div class="player-locked">
              <p class="player-locked__title">Members feature</p>
              <p class="player-locked__text">Coach development reports are part of the Family Membership.</p>
            </div>
          @elseif (!empty($latestReport))
            <p class="text-[12px] text-zinc-400 mb-2">
              Latest: {{ $latestReport['coach'] ? 'from '.$latestReport['coach'] : 'shared report' }}
              @if (!empty($latestReport['created_at']))
                · {{ $latestReport['created_at'] }}
              @endif
            </p>
            <p class="text-[13px] text-zinc-400 leading-[1.65] font-light">{{ \Illuminate\Support\Str::limit($latestReport['summary'] ?: $latestReport['focus'], 220) }}</p>
          @else
            <p class="text-[13px] text-zinc-400 leading-[1.65] font-light">When your coach shares a session report, the focus and home plan will show up here.</p>
          @endif
          <a href="{{ $reportsFallback }}" class="player-req-cta mt-4 inline-flex" data-reports-open>
            {{ ($memberAccess ?? true) && count($reports ?? []) > 0 ? 'View reports ('.count($reports).')' : 'View reports' }}
          </a>
        </article>

        {{-- Videos --}}
        <article class="player-panel motion-item motion-soft-up" style="--motion-delay:100ms" id="videos-for-you">
          <p class="player-section-kicker">Recommended</p>
          <h2 class="player-panel-title mb-3">Videos for you</h2>
          <div class="space-y-3">
            @forelse ($sharedVideos as $video)
              <div class="player-video-card">
                <button
                  type="button"
                  class="player-video-card__main"
                  data-play-video
                  data-video-title="{{ $video['title'] }}"
                  data-video-url="{{ $video['url'] }}"
                  data-video-meta="{{ $video['meta'] }}"
                  data-video-source="{{ !empty($video['is_upload']) ? 'upload' : 'url' }}"
                  @if (!empty($video['download_url'])) data-video-download="{{ $video['download_url'] }}" @endif
                >
                  <div
                    class="player-video-thumb{{ !empty($video['thumbnail']) ? ' has-image' : '' }}"
                    @if (!empty($video['thumbnail'])) style="background-image:url('{{ $video['thumbnail'] }}')" @endif
                    aria-hidden="true"
                  >
                    <span class="player-video-thumb__play">
                      <svg class="w-4 h-4 ml-0.5" viewBox="0 0 24 24" fill="currentColor"><path d="M8 5v14l11-7z"/></svg>
                    </span>
                  </div>
                  <div class="player-video-copy">
                    <p class="player-video-title" title="{{ $video['title'] }}">{{ \Illuminate\Support\Str::limit($video['title'], 72) }}</p>
                    <p class="player-video-meta" title="{{ $video['meta'] }}">{{ \Illuminate\Support\Str::limit($video['meta'], 64) }}</p>
                    <span class="player-video-play-label">Play video</span>
                  </div>
                </button>
                @if (!empty($video['download_url']))
                  <a
                    href="{{ $video['download_url'] }}"
                    class="player-video-download"
                    download
                    aria-label="Download {{ $video['title'] }}"
                  >Download</a>
                @endif
              </div>
            @empty
              <div class="player-video-empty">
                <p class="text-[13px] font-semibold text-white">No videos yet</p>
                <p class="text-[12px] text-zinc-400 mt-1">When your coach shares a training clip, it will show up here.</p>
              </div>
            @endforelse
          </div>
        </article>

        {{-- Milestones --}}
        <article class="player-panel motion-item motion-soft-up" style="--motion-delay:180ms">
          <p class="player-section-kicker">Achievements</p>
          <h2 class="player-panel-title mb-3">Your milestones</h2>
          <div class="flex flex-wrap gap-2">
            @foreach ($milestones as $milestone)
              <span class="player-milestone {{ $milestone['earned'] ? 'is-earned' : 'is-locked' }}">
                @if ($milestone['icon'] === 'bolt')
                  <svg class="w-3.5 h-3.5 {{ $milestone['earned'] ? 'text-brand-red' : '' }}" viewBox="0 0 24 24" fill="currentColor"><path d="M13 2 3 14h9l-1 8 10-12h-9l1-8z"/></svg>
                @elseif ($milestone['icon'] === 'star')
                  <svg class="w-3.5 h-3.5 {{ $milestone['earned'] ? 'text-brand-red' : '' }}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M12 2l3.09 6.26L22 9.27l-5 4.87 1.18 6.88L12 17.77l-6.18 3.25L7 14.14 2 9.27l6.91-1.01L12 2z"/></svg>
                @else
                  <svg class="w-3.5 h-3.5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="3" y="11" width="18" height="11" rx="2"/><path d="M7 11V7a5 5 0 0 1 10 0v4"/></svg>
                @endif
                {{ $milestone['label'] }}
              </span>
            @endforeach
          </div>
          @if ($completedCount === 0)
            <p class="text-[12px] text-zinc-400 mt-3 leading-[1.55]">Complete sessions to unlock milestones.</p>
          @endif
        </article>
      </aside>
    </div>

    {{-- Upgrade (non-members only) --}}
    @unless (($membership['active'] ?? false))
    <section class="player-upgrade-banner mt-8 lg:mt-10 px-6 py-7 sm:px-8 sm:py-8 flex flex-col md:flex-row md:items-center md:justify-between gap-5 text-white motion-item motion-soft-up">
      <div>
        <p class="text-[11px] uppercase tracking-[0.1em] text-brand-red font-bold mb-2">Family Membership</p>
        <h2 class="text-[1.35rem] sm:text-[1.5rem] font-semibold mb-2">Unlock deeper progress tracking</h2>
        <p class="text-[13px] sm:text-[14px] text-zinc-400 leading-[1.65] font-light max-w-xl">Open Group Sessions, coach reports and skill progress, for ${{ number_format((float) ($membership['price'] ?? 10), 0) }}/month.</p>
      </div>
      <a href="#membership" class="inline-flex items-center justify-center px-6 py-3 rounded-full bg-brand-red hover:bg-brand-red-hover text-white text-sm font-semibold shadow-brand-glow transition-all shrink-0">See membership</a>
    </section>
    @endunless
  </div>
</main>

{{-- Coach reports pop-up. Report text is only in the page for members. --}}
<dialog class="player-dialog" aria-labelledby="reportsDialogTitle" data-reports-dialog>
  <div class="player-dialog__inner" data-lenis-prevent>
    <button type="button" class="player-dialog__close" data-dialog-close aria-label="Close">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
    </button>
    <p class="player-section-kicker">Coach reports</p>
    @if (! ($memberAccess ?? true))
      <h2 id="reportsDialogTitle" class="player-panel-title player-dialog__title mb-3" tabindex="-1" autofocus>Reports are for members</h2>
      <p class="player-dialog__lead" data-reports-upsell>To receive and view reports from your coach, become a CoachNear member for ${{ number_format((float) ($membership['price'] ?? 10), 0) }} per month.</p>
      @include('partials.membership-terms')
      <form method="POST" action="{{ route('subscription.checkout') }}">
        @csrf
        <button type="submit" class="player-req-cta player-req-cta--block">Become a Member</button>
      </form>
      <button type="button" class="player-dialog__later" data-dialog-close>Not now</button>
    @elseif (empty($reports))
      <h2 id="reportsDialogTitle" class="player-panel-title player-dialog__title mb-3" tabindex="-1" autofocus>No reports yet</h2>
      <p class="player-dialog__lead">After a session, your coach can share a report with what went well, what to work on and a home training plan. It will show up here.</p>
      <button type="button" class="player-req-cta player-req-cta--block mt-5" data-dialog-close>Got it</button>
    @else
      <h2 id="reportsDialogTitle" class="player-panel-title player-dialog__title mb-1" tabindex="-1" autofocus>Your reports</h2>
      <p class="text-[12px] text-zinc-400 mb-3">{{ count($reports) }} {{ count($reports) === 1 ? 'report' : 'reports' }} from your {{ collect($reports)->pluck('coach')->filter()->unique()->count() === 1 ? 'coach' : 'coaches' }}, newest first.</p>
      <div class="player-dialog__reports">
        @foreach ($reports as $report)
          <details class="player-dialog__report" @if ($loop->first) open @endif>
            <summary>
              <span>{{ $report['coach'] ?: 'Your coach' }}</span>
              <span class="player-dialog__date">{{ $report['created_at'] }}</span>
            </summary>
            <div class="player-report-body">
              <p><strong>Focus of the week</strong><br>{{ $report['focus'] }}</p>
              <p><strong>What went well</strong><br>{{ $report['went_well'] }}</p>
              <p><strong>Needs work</strong><br>{{ $report['needs_work'] }}</p>
              <p><strong>Home training plan</strong><br>{!! nl2br(e($report['home_plan'])) !!}</p>
            </div>
          </details>
        @endforeach
      </div>
    @endif
  </div>
</dialog>

@include('partials.video-player-modal')
@endsection

@push('scripts')
  <script src="{{ asset('assets/js/coach-profile.js') }}?v={{ @filemtime(public_path('assets/js/coach-profile.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/player-dashboard.js') }}?v={{ @filemtime(public_path('assets/js/player-dashboard.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/video-player-modal.js') }}?v={{ @filemtime(public_path('assets/js/video-player-modal.js')) ?: time() }}"></script>
@endpush
