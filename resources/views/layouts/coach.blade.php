<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <link rel="icon" href="{{ asset('assets/favicon.ico') }}" sizes="any">
  <link rel="icon" type="image/svg+xml" href="{{ asset('assets/favicon.svg') }}">
  <title>@yield('title', 'Coach Dashboard') · CoachNow</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: { sans: ['"Plus Jakarta Sans"', 'sans-serif'] },
          colors: {
            brand: {
              red: '#DA020C',
              'red-hover': '#BF020A',
              dark: '#191615'
            }
          }
        }
      }
    }
  </script>
  <link rel="stylesheet" href="{{ asset('assets/css/admin.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/css/coach-portal.css') }}?v={{ @filemtime(public_path('assets/css/coach-portal.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/scroll-progress.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/css/form-busy.css') }}?v={{ @filemtime(public_path('assets/css/form-busy.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/dialog.css') }}?v={{ @filemtime(public_path('assets/css/dialog.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/coach-photo.css') }}?v={{ @filemtime(public_path('assets/css/coach-photo.css')) ?: time() }}">
  @stack('styles')
</head>
<body class="admin-body font-sans antialiased">
  @include('partials.scroll-ui')
  <div id="coachSidebarBackdrop" class="admin-sidebar-backdrop" aria-hidden="true"></div>

  <div class="admin-shell">
    @include('partials.coach.sidebar')

    <div class="admin-main">
      <header class="admin-topbar">
        <div class="flex items-center gap-3 min-w-0">
          <button type="button" id="coachMenuBtn" class="admin-menu-btn" aria-label="Open menu">
            <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M4 6h16M4 12h16M4 18h16"/></svg>
          </button>
          <div class="admin-page-title">
            <h1>@yield('page_title')</h1>
            <p>@yield('page_subtitle')</p>
          </div>
        </div>
        <div class="admin-topbar-actions">
          @php $openSessionRequestCount = collect($sessionRequests ?? [])->where('status', 'open')->count(); @endphp
          <button
            type="button"
            id="coachSessionRequestsBell"
            class="coach-req-bell"
            aria-label="Open session requests"
            aria-expanded="false"
            aria-controls="coachSessionRequestsModal"
          >
            <svg width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
              <path d="M6 8a6 6 0 0 1 12 0c0 7 3 9 3 9H3s3-2 3-9"/>
              <path d="M10.3 21a1.94 1.94 0 0 0 3.4 0"/>
            </svg>
            <span class="coach-req-bell__badge" id="coachSessionRequestsBadge" @if ($openSessionRequestCount === 0) hidden @endif>{{ $openSessionRequestCount }}</span>
          </button>
          @yield('topbar_actions')
        </div>
      </header>

      <main class="admin-content">
        @if (session('success'))
          <div class="admin-alert admin-alert--success" role="status">
            <span class="admin-alert__icon" aria-hidden="true">
              <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 6 9 17l-5-5"/></svg>
            </span>
            <div class="admin-alert__body">
              <p class="admin-alert__label">Success</p>
              <p class="admin-alert__text">{{ session('success') }}</p>
            </div>
          </div>
        @endif
        @if (session('error'))
          <div class="admin-alert admin-alert--error" role="alert">
            <div class="admin-alert__body">
              <p class="admin-alert__label">Notice</p>
              <p class="admin-alert__text">{{ session('error') }}</p>
            </div>
          </div>
        @endif
        @yield('content')
      </main>
    </div>
  </div>

  @include('partials.coach.session-requests-modal', [
    'sessionRequests' => $sessionRequests ?? [],
    'currentCoachId' => $currentCoachId ?? null,
    'sessionRequestsIsAdmin' => $sessionRequestsIsAdmin ?? false,
  ])

  @php
    $pusherKey = config('broadcasting.connections.pusher.key');
    $pusherCluster = config('broadcasting.connections.pusher.options.cluster', 'mt1');
    $broadcastDriver = config('broadcasting.default');
    $pusherEnabled = $broadcastDriver === 'pusher' && filled($pusherKey);
    $realtimeDisabledReason = $pusherEnabled
      ? null
      : ($broadcastDriver !== 'pusher'
        ? 'BROADCAST_CONNECTION is "'.$broadcastDriver.'". Set it to "pusher" on this server.'
        : 'PUSHER_APP_KEY is missing.');
  @endphp
  @if ($pusherEnabled)
    <script src="https://js.pusher.com/8.4.0/pusher.min.js"></script>
    <script src="https://cdn.jsdelivr.net/npm/laravel-echo@1.16.1/dist/echo.iife.js"></script>
    <script>
      (function () {
        const EchoGlobal = window.Echo;
        const EchoClass = (typeof EchoGlobal === 'function')
          ? EchoGlobal
          : (EchoGlobal && EchoGlobal.default ? EchoGlobal.default : null);

        window.CoachNowRealtime = {
          enabled: Boolean(EchoClass),
          key: @json($pusherKey),
          cluster: @json($pusherCluster),
          reason: null
        };

        if (!EchoClass) {
          window.CoachNowRealtime.enabled = false;
          window.CoachNowRealtime.reason = 'Laravel Echo failed to load.';
          return;
        }

        window.Pusher = window.Pusher || Pusher;
        window.Echo = new EchoClass({
          broadcaster: 'pusher',
          key: window.CoachNowRealtime.key,
          cluster: window.CoachNowRealtime.cluster,
          forceTLS: true,
          enabledTransports: ['ws', 'wss'],
          authEndpoint: '/broadcasting/auth',
          auth: {
            headers: {
              'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]')?.content || '',
              'X-Requested-With': 'XMLHttpRequest'
            }
          }
        });
      })();
    </script>
  @else
    <script>
      window.CoachNowRealtime = {
        enabled: false,
        reason: @json($realtimeDisabledReason)
      };
    </script>
  @endif

  <script>
    window.CoachNowCoachId = @json($currentCoachId ?? null);
    window.CoachNowCoachStatus = @json($currentCoachStatus ?? null);
    window.CoachNowIsAdmin = @json((bool) ($sessionRequestsIsAdmin ?? false));
  </script>
  <script src="{{ asset('assets/js/form-busy.js') }}?v={{ @filemtime(public_path('assets/js/form-busy.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/dialog.js') }}?v={{ @filemtime(public_path('assets/js/dialog.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/coach-dashboard.js') }}?v={{ @filemtime(public_path('assets/js/coach-dashboard.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/coach-session-requests.js') }}?v={{ @filemtime(public_path('assets/js/coach-session-requests.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/scroll-progress.js') }}"></script>
  @stack('scripts')
</body>
</html>
