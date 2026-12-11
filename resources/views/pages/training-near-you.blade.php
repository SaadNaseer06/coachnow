@extends('layouts.app')

@section('title', 'Training Near You | CoachNear')
@section('meta_description', 'Discover open group sessions, camps and requested sessions near you — filter by type, distance, sport, and age.')

@push('styles')
  <link rel="stylesheet" href="{{ asset('assets/css/find-a-coach.css') }}?v={{ @filemtime(public_path('assets/css/find-a-coach.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/training-near-you.css') }}?v={{ @filemtime(public_path('assets/css/training-near-you.css')) ?: time() }}">
@endpush

@section('content')
@php
  // Signed-in parents without a membership are asked to join before booking an open group.
  $memberPrompt = (bool) auth()->user()?->isAthlete() && ! auth()->user()->hasMemberAccess();
@endphp
<main>

  <section id="hero"
    class="relative min-h-[520px] lg:min-h-[560px] pt-[106px] pb-[64px] flex items-center bg-zinc-950 text-white overflow-hidden"
    style="
      background-image:
        linear-gradient(90deg, rgba(12,13,14,0.82) 0%, rgba(12,13,14,0.58) 34%, rgba(12,13,14,0.12) 68%, rgba(12,13,14,0.02) 100%),
        linear-gradient(180deg, rgba(12,13,14,0.10) 0%, rgba(12,13,14,0.08) 43%, rgba(10,11,12,0.58) 100%),
        url('{{ asset("assets/hero-bg.png") }}');
      background-size: cover;
      background-position: center bottom;
    ">
    <div class="max-w-[1506px] mx-auto px-5 sm:px-8 lg:px-12 xl:px-16 2xl:px-20 w-full relative z-10">
      <div
        class="inline-flex items-center px-4 py-2 xl:px-5 xl:py-2.5 rounded-full bg-brand-red text-white text-xs sm:text-sm xl:text-[0.95rem] font-medium tracking-[0.01em] uppercase mb-4 xl:mb-5 shadow-[0_4px_14px_rgba(218,2,12,0.3)]">
        FIND. BOOK. PLAY.
      </div>

      <h1 class="max-w-[900px] text-4xl sm:text-5xl md:text-[3.35rem] lg:text-[3.65rem] xl:text-[3.9rem] font-medium tracking-[0.01em] text-white leading-none mb-4 xl:mb-5">
        Training Near You
      </h1>

      <p class="text-[12px] sm:text-[12.5px] md:text-[13px] lg:text-[14px] xl:text-[15px] text-zinc-200/90 max-w-[650px] xl:max-w-[720px] tracking-[0.002em] leading-[1.55] mb-[36px] xl:mb-[40px] font-light">
        Browse open group sessions and camps coaches have shared publicly, plus group sessions other families requested. Filter by type, distance, sport, and age, then book or join when a spot fits.
      </p>

      <form id="tnyFilters" method="GET" action="{{ route('training-near-you') }}" class="w-full max-w-[1100px]">
        <input type="hidden" name="lat" id="tnyLat" value="{{ $filters['lat'] ?? '' }}">
        <input type="hidden" name="lng" id="tnyLng" value="{{ $filters['lng'] ?? '' }}">
        <input type="hidden" name="type" id="tnyType" value="{{ $type }}">

        <div class="tny-search-bar">
          <div class="tny-search-bar__field tny-search-bar__field--grow">
            <label for="tnyLocation">Location</label>
            <div class="tny-search-bar__control">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                <path d="M21 10c0 7-9 13-9 13s-9-6-9-13a9 9 0 0 1 18 0z"></path>
                <circle cx="12" cy="10" r="3"></circle>
              </svg>
              <input
                type="text"
                id="tnyLocation"
                name="location"
                value="{{ $locationQuery }}"
                placeholder="City, park, or ZIP"
                autocomplete="off"
              >
              @php
                $hasLocationFilter = filled($filters['lat'] ?? null)
                  || filled($filters['lng'] ?? null)
                  || filled($locationQuery);
              @endphp
              <button
                type="button"
                class="tny-search-bar__clear"
                id="tnyClearLocation"
                title="Clear location — show all areas"
                aria-label="Clear location filter"
                @unless ($hasLocationFilter) hidden @endunless
              >
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path d="M18 6 6 18M6 6l12 12"></path>
                </svg>
              </button>
              <button type="button" class="tny-search-bar__locate" id="tnyNearMe" title="Use my location" aria-label="Use my location">
                <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <circle cx="12" cy="12" r="3"></circle>
                  <path d="M12 2v3M12 19v3M2 12h3M19 12h3"></path>
                </svg>
              </button>
            </div>
          </div>

          <div class="tny-search-bar__divider" aria-hidden="true"></div>

          <div class="tny-search-bar__field">
            <label for="tnyRadius">Radius</label>
            <div class="tny-search-bar__control">
              <select id="tnyRadius" name="radius">
                <option value="any" @selected($radius === null)>Any distance</option>
                @foreach ([5, 10, 20] as $miles)
                  <option value="{{ $miles }}" @selected($radius === $miles)>{{ $miles }} miles</option>
                @endforeach
              </select>
            </div>
          </div>

          <div class="tny-search-bar__divider" aria-hidden="true"></div>

          <div class="tny-search-bar__field">
            <label for="tnySport">Sport</label>
            <div class="tny-search-bar__control">
              <select id="tnySport" name="sport">
                <option value="">All sports</option>
                @foreach ($sports as $sportOption)
                  <option value="{{ $sportOption }}" @selected(strcasecmp((string) $sport, (string) $sportOption) === 0)>{{ $sportOption }}</option>
                @endforeach
              </select>
            </div>
          </div>

          <div class="tny-search-bar__divider" aria-hidden="true"></div>

          <div class="tny-search-bar__field">
            <label for="tnyAge">Age</label>
            <div class="tny-search-bar__control">
              <select id="tnyAge" name="age">
                <option value="">All ages</option>
                @foreach ($ageOptions as $ageOption)
                  <option value="{{ $ageOption }}" @selected($age === $ageOption)>{{ $ageOption }}</option>
                @endforeach
              </select>
            </div>
          </div>

          <button type="submit" class="tny-search-bar__submit">Search</button>
        </div>

        <p class="mt-3 text-[12px] sm:text-[13px] text-zinc-300/85 font-light" id="tnyStatus">
          @if ($geocodeFailed)
            Couldn’t find that location — try a city or ZIP, or use your current location.
          @elseif ($searchOrigin)
            @if ($radius)
              Showing opportunities within {{ $radius }} miles of {{ $searchOrigin['label'] ?? 'your search' }} · next 8 weeks
            @else
              Showing every session in the next 8 weeks, nearest to {{ $searchOrigin['label'] ?? 'your search' }} first
            @endif
            <button type="button" class="tny-reset-link" id="tnyClearLocationStatus" data-tny-clear-location>
              Clear location · show all areas
            </button>
          @else
            Showing every session in the next 8 weeks. Add a location or use the locate icon to sort by distance.
          @endif
        </p>
      </form>
    </div>
  </section>

  <section class="pt-10 pb-12 lg:pt-12 lg:pb-14 bg-[#0C0D0E] text-white">
    <div class="max-w-[1220px] mx-auto px-6 sm:px-8 lg:px-12 xl:px-16">

      @php
        // Filter by kind: open groups (yellow), requested sessions (red) and camps (purple).
        $typeOptions = ['all' => 'All', 'group' => 'Open groups', 'request' => 'Requested sessions', 'camp' => 'Camps'];
        $typeNames = ['group' => 'open groups', 'request' => 'requested sessions', 'camp' => 'camps'];
        $typeCounts = ['all' => count($openSessions), 'group' => 0, 'request' => 0, 'camp' => 0];
        foreach ($openSessions as $row) {
          $typeCounts[$row['category'] ?? 'group'] = ($typeCounts[$row['category'] ?? 'group'] ?? 0) + 1;
        }
      @endphp
      <div>
        <div class="flex flex-col sm:flex-row sm:items-end sm:justify-between gap-3 mb-4">
          <div>
            <h2 class="text-[1.5rem] sm:text-[1.75rem] lg:text-[1.95rem] font-medium tracking-[-0.02em] text-white leading-tight">Open Group Sessions</h2>
            <p class="mt-1.5 text-[13px] text-zinc-400 font-light">Coaches' open groups and camps, and group sessions families requested that anyone can join</p>
          </div>
          <p class="text-[12px] text-zinc-500 shrink-0"><span id="tnyListedCount">{{ $typeCounts[$type] ?? count($openSessions) }}</span> listed</p>
        </div>

        <div class="tny-types" role="group" aria-label="Show session types">
          @foreach ($typeOptions as $key => $label)
            <button type="button" class="tny-type{{ $type === $key ? ' is-active' : '' }}" data-tny-type="{{ $key }}" aria-pressed="{{ $type === $key ? 'true' : 'false' }}">
              @if ($key !== 'all')
                <i class="tny-legend__dot tny-legend__dot--{{ $key === 'request' ? 'requested' : $key }}" aria-hidden="true"></i>
              @endif
              {{ $label }}
              <span class="tny-type__count">{{ $typeCounts[$key] }}</span>
            </button>
          @endforeach
        </div>

        <div class="tny-legend" aria-label="Colour key">
          <span><i class="tny-legend__dot tny-legend__dot--group" aria-hidden="true"></i>Open group: a coach's session, book a spot</span>
          <span><i class="tny-legend__dot tny-legend__dot--camp" aria-hidden="true"></i>Camp: a coach's camp or clinic, book a spot</span>
          <span><i class="tny-legend__dot tny-legend__dot--requested" aria-hidden="true"></i>Requested session: a family asked for it, join for free</span>
        </div>

        @if (count($openSessions))
          <div class="tny-grid">
            @foreach ($openSessions as $item)
              @php
                $category = $item['category'] ?? (($item['kind'] ?? 'group') === 'request' ? 'request' : 'group');
                $hiddenByType = $type !== 'all' && $category !== $type;
              @endphp
              @if ($category === 'request')
                <article class="tny-card is-requested" data-category="request" @if ($hiddenByType) hidden @endif>
                  <div class="tny-card__top">
                    <div>
                      <span class="tny-badge tny-badge--requested">Requested session</span>
                      @if (!empty($item['status_label']))
                        <span class="tny-badge tny-badge--status">{{ $item['status_label'] }}</span>
                      @endif
                      @if (!empty($item['urgent']))
                        <span class="tny-badge tny-badge--urgent">Urgent request</span>
                      @endif
                      <h3>{{ $item['title'] }}</h3>
                    </div>
                    @if ($item['distance_miles'] !== null)
                      <span class="tny-card__dist">{{ number_format((float) $item['distance_miles'], 1) }} mi</span>
                    @endif
                  </div>
                  <div class="tny-card__meta">
                    <span><strong>Coach:</strong> {{ $item['coach_name'] ?: 'Not yet, coaches are being asked' }}</span>
                    @if (!empty($item['sport']))
                      <span><strong>Sport:</strong> {{ $item['sport'] }}</span>
                    @endif
                    <span><strong>When:</strong> {{ $item['date_label'] }} · {{ $item['time_label'] }}</span>
                    <span><strong>Where:</strong> {{ $item['location_name'] }}{{ !empty($item['location_area']) ? ' · '.$item['location_area'] : '' }}</span>
                    @if (!empty($item['age_range']))
                      <span><strong>Ages:</strong> {{ $item['age_range'] }}</span>
                    @endif
                    <span><strong>{{ ! empty($item['price_is_set']) ? 'Price' : 'Budget' }}:</strong> {{ $item['price_label'] }}</span>
                    <span><strong>Players:</strong> {{ $item['capacity_label'] }}</span>
                  </div>
                  <div class="tny-card__actions">
                    <a class="tny-btn tny-btn--primary" href="{{ $item['view_url'] ?? route('request-session') }}">{{ $item['view_label'] ?? 'View & join' }}</a>
                  </div>
                </article>
              @else
                <article class="tny-card {{ $category === 'camp' ? 'is-camp' : 'is-group' }}" data-category="{{ $category }}" @if ($hiddenByType) hidden @endif>
                  <div class="tny-card__top">
                    <div>
                      @if ($category === 'camp')
                        <span class="tny-badge tny-badge--camp">Camp</span>
                      @else
                        <span class="tny-badge tny-badge--group">Open group</span>
                      @endif
                      @if (!empty($item['full']))
                        <span class="tny-badge tny-badge--full">Full</span>
                      @endif
                      <h3>{{ $item['title'] }}</h3>
                    </div>
                    @if ($item['distance_miles'] !== null)
                      <span class="tny-card__dist">{{ number_format((float) $item['distance_miles'], 1) }} mi</span>
                    @endif
                  </div>
                  <div class="tny-card__meta">
                    <span><strong>Coach:</strong> {{ $item['coach_name'] }}</span>
                    @if (!empty($item['sport']))
                      <span><strong>Sport:</strong> {{ $item['sport'] }}</span>
                    @endif
                    <span><strong>When:</strong> {{ $item['date_label'] }} · {{ $item['time_label'] }}</span>
                    <span><strong>Where:</strong> {{ $item['location_name'] }}{{ !empty($item['location_area']) ? ' · '.$item['location_area'] : '' }}</span>
                    @if (!empty($item['age_range']))
                      <span><strong>Ages:</strong> {{ $item['age_range'] }}</span>
                    @endif
                    <span><strong>Price:</strong> {{ $item['price_label'] }}</span>
                    <span><strong>Spots:</strong> {{ $item['capacity_label'] }}{{ isset($item['spots_remaining']) && $item['spots_remaining'] !== null ? ' · '.$item['spots_remaining'].' left' : '' }}</span>
                  </div>
                  <div class="tny-card__actions">
                    @if (!empty($item['joinable']) && !empty($item['book_url']))
                      <a class="tny-btn tny-btn--primary" href="{{ auth()->check() ? $item['book_url'] : route('login').'?redirect='.urlencode($item['book_url']) }}" @if($memberPrompt) data-member-only @endif>Book Now</a>
                    @elseif (!empty($item['share_url']))
                      <a class="tny-btn tny-btn--primary" href="{{ $item['share_url'] }}">View session</a>
                    @endif
                    @if (!empty($item['coach_token']))
                      <a class="tny-btn tny-btn--ghost" href="{{ route('coach-profile', $item['coach_token']) }}">Coach profile</a>
                    @endif
                  </div>
                </article>
              @endif
            @endforeach
          </div>
          <div class="tny-empty" id="tnyTypeEmpty" @unless ($type !== 'all' && ($typeCounts[$type] ?? 0) === 0) hidden @endunless>
            No <span id="tnyTypeEmptyName">{{ $typeNames[$type] ?? 'sessions' }}</span>
            @if ($searchOrigin && $radius) within {{ $radius }} miles @endif
            in the next 8 weeks.
            <button type="button" class="tny-reset-link" data-tny-type="all">Show all types</button>
          </div>
        @else
          <div class="tny-empty">
            No open group sessions, camps or requested sessions
            @if ($searchOrigin && $radius) within {{ $radius }} miles @endif
            in the next 8 weeks.
            @if ($searchOrigin && $radius) Try Any distance. @endif
            @if (! auth()->check() || auth()->user()->isAthlete())
              <a href="{{ route('request-session') }}">Request a Coach</a> and other families can join you.
            @endif
            @if ($searchOrigin)
              <button type="button" class="tny-reset-link tny-reset-link--block" data-tny-clear-location>
                Clear location · show all areas
              </button>
            @endif
          </div>
        @endif

        @if (! auth()->check() || auth()->user()->isAthlete())
          <p class="tny-cta">
            Don’t see what you need? <a href="{{ route('request-session') }}">Request a Coach</a>. It’s free, and other families nearby can join your session.
          </p>
        @endif
      </div>

    </div>
  </section>
</main>
@if ($memberPrompt)
  @include('partials.membership-prompt')
@endif
@endsection

@push('scripts')
<script>
(() => {
  const form = document.getElementById('tnyFilters');
  const nearBtn = document.getElementById('tnyNearMe');
  const clearBtn = document.getElementById('tnyClearLocation');
  const latEl = document.getElementById('tnyLat');
  const lngEl = document.getElementById('tnyLng');
  const locationEl = document.getElementById('tnyLocation');
  const statusEl = document.getElementById('tnyStatus');
  const typeInput = document.getElementById('tnyType');
  const listedCount = document.getElementById('tnyListedCount');
  const typeEmpty = document.getElementById('tnyTypeEmpty');
  const typeEmptyName = document.getElementById('tnyTypeEmptyName');
  const TYPE_NAMES = { group: 'open groups', request: 'requested sessions', camp: 'camps' };
  const STORE_KEY = 'coachnow.tny.origin';
  const SKIP_AUTO_KEY = 'coachnow.tny.skipAutoLocate';
  const MAX_AGE_MS = 12 * 60 * 60 * 1000;

  const readSaved = () => {
    try {
      const saved = JSON.parse(localStorage.getItem(STORE_KEY) || 'null');
      if (saved && Number.isFinite(saved.lat) && Number.isFinite(saved.lng) && Date.now() - saved.ts < MAX_AGE_MS) {
        return saved;
      }
    } catch {}
    return null;
  };

  const save = (lat, lng) => {
    try {
      localStorage.setItem(STORE_KEY, JSON.stringify({ lat, lng, ts: Date.now() }));
      localStorage.removeItem(SKIP_AUTO_KEY);
    } catch {}
  };

  const syncClearVisibility = () => {
    if (!clearBtn) return;
    const active = Boolean(
      (latEl?.value || '').trim()
      || (lngEl?.value || '').trim()
      || (locationEl?.value || '').trim()
    );
    clearBtn.hidden = !active;
  };

  const clearLocationFilter = () => {
    try {
      localStorage.removeItem(STORE_KEY);
      localStorage.setItem(SKIP_AUTO_KEY, '1');
    } catch {}
    if (latEl) latEl.value = '';
    if (lngEl) lngEl.value = '';
    if (locationEl) locationEl.value = '';
    syncClearVisibility();
    // Drop lat/lng/location so the page shows all areas (keep sport/age/radius).
    const url = new URL(form?.action || window.location.href, window.location.origin);
    const radius = document.getElementById('tnyRadius')?.value;
    const sport = document.getElementById('tnySport')?.value;
    const age = document.getElementById('tnyAge')?.value;
    const type = typeInput?.value;
    if (radius) url.searchParams.set('radius', radius);
    if (sport) url.searchParams.set('sport', sport);
    if (age) url.searchParams.set('age', age);
    if (type && type !== 'all') url.searchParams.set('type', type);
    window.location.href = url.pathname + (url.searchParams.toString() ? `?${url.searchParams}` : '');
  };

  const searchFrom = (lat, lng) => {
    if (latEl) latEl.value = String(lat);
    if (lngEl) lngEl.value = String(lng);
    if (locationEl && !locationEl.value.trim()) locationEl.value = 'Near me';
    syncClearVisibility();
    form?.submit();
  };

  document.querySelectorAll('[data-tny-clear-location]').forEach((el) => {
    el.addEventListener('click', (e) => {
      e.preventDefault();
      clearLocationFilter();
    });
  });
  clearBtn?.addEventListener('click', (e) => {
    e.preventDefault();
    clearLocationFilter();
  });
  syncClearVisibility();

  // All kinds together, or only open groups, requested sessions or camps. The page already
  // holds every card, so switching is instant; the choice stays in the address and searches.
  const cards = Array.from(document.querySelectorAll('.tny-grid > .tny-card[data-category]'));
  const showType = (type) => {
    if (!['all', 'group', 'request', 'camp'].includes(type)) type = 'all';
    let shown = 0;
    cards.forEach((card) => {
      const match = type === 'all' || card.dataset.category === type;
      card.hidden = !match;
      if (match) shown += 1;
    });
    document.querySelectorAll('.tny-type').forEach((btn) => {
      const active = btn.dataset.tnyType === type;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-pressed', active ? 'true' : 'false');
    });
    if (listedCount) listedCount.textContent = String(shown);
    if (typeEmpty) typeEmpty.hidden = !(type !== 'all' && shown === 0);
    if (typeEmptyName && TYPE_NAMES[type]) typeEmptyName.textContent = TYPE_NAMES[type];
    if (typeInput) typeInput.value = type;
    try {
      const url = new URL(window.location.href);
      if (type === 'all') url.searchParams.delete('type'); else url.searchParams.set('type', type);
      history.replaceState(null, '', url.pathname + (url.searchParams.toString() ? `?${url.searchParams}` : '') + url.hash);
    } catch {}
  };
  document.querySelectorAll('[data-tny-type]').forEach((el) => {
    el.addEventListener('click', (e) => {
      e.preventDefault();
      showType(el.dataset.tnyType);
    });
  });

  const locate = ({ onFail } = {}) => {
    if (!navigator.geolocation) {
      onFail?.('Location is not available in this browser.');
      return;
    }
    navigator.geolocation.getCurrentPosition((pos) => {
      save(pos.coords.latitude, pos.coords.longitude);
      searchFrom(pos.coords.latitude, pos.coords.longitude);
    }, () => {
      onFail?.('Couldn’t access your location. Allow location access or type a city/ZIP.');
    }, { enableHighAccuracy: false, timeout: 10000, maximumAge: 10 * 60 * 1000 });
  };

  nearBtn?.addEventListener('click', () => {
    nearBtn.disabled = true;
    nearBtn.classList.add('is-loading');
    locate({
      onFail: (msg) => {
        nearBtn.disabled = false;
        nearBtn.classList.remove('is-loading');
        if (statusEl) statusEl.textContent = msg;
      },
    });
  });

  // First visit (no search yet): show sessions near the user automatically —
  // unless they just cleared the location filter.
  const params = new URLSearchParams(window.location.search);
  const hasSearch = params.has('location') || params.has('lat') || params.has('lng');
  const skipAuto = (() => {
    try { return localStorage.getItem(SKIP_AUTO_KEY) === '1'; } catch { return false; }
  })();
  if (!hasSearch && !skipAuto) {
    const saved = readSaved();
    if (saved) {
      if (statusEl) statusEl.textContent = 'Finding sessions near you…';
      searchFrom(saved.lat, saved.lng);
    } else if (navigator.geolocation) {
      const tryLocate = () => {
        if (statusEl) statusEl.textContent = 'Finding sessions near you…';
        locate({
          onFail: () => {
            if (statusEl) statusEl.textContent = 'Showing the next 8 weeks. Add a location or tap “Use my location” to see sessions near you.';
          },
        });
      };
      if (navigator.permissions?.query) {
        navigator.permissions.query({ name: 'geolocation' })
          .then((status) => { if (status.state !== 'denied') tryLocate(); })
          .catch(tryLocate);
      } else {
        tryLocate();
      }
    }
  }

  locationEl?.addEventListener('input', () => {
    if (latEl) latEl.value = '';
    if (lngEl) lngEl.value = '';
    syncClearVisibility();
  });
})();
</script>
@endpush
