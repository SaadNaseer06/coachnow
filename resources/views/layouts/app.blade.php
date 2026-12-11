<!DOCTYPE html>
<html lang="en" class="hero-motion-pending">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="csrf-token" content="{{ csrf_token() }}">
  <link rel="icon" href="{{ asset('assets/favicon.ico') }}" sizes="any">
  <link rel="icon" type="image/svg+xml" href="{{ asset('assets/favicon.svg') }}">
  <link rel="icon" type="image/png" href="{{ asset('assets/favicon-32.png') }}" sizes="32x32">
  <link rel="icon" type="image/png" href="{{ asset('assets/favicon-192.png') }}" sizes="192x192">
  <link rel="apple-touch-icon" href="{{ asset('assets/apple-touch-icon.png') }}">
  <title>@yield('title', 'CoachNear')</title>
  <meta name="description" content="@yield('meta_description', 'Discover and book vetted local soccer coaches tailored to your skill level, age group, and schedule.')">
  @stack('meta')

  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Plus+Jakarta+Sans:ital,wght@0,300;0,400;0,500;0,600;0,700;0,800;1,400;1,600;1,700&display=swap" rel="stylesheet">

  <script src="https://cdn.tailwindcss.com"></script>
  <script>
    tailwind.config = {
      theme: {
        extend: {
          fontFamily: {
            sans: ['"Plus Jakarta Sans"', '-apple-system', 'BlinkMacSystemFont', 'sans-serif'],
          },
          colors: {
            brand: {
              red: '#DA020C',
              'red-hover': '#BF020A',
              'red-light': '#FFF0F1',
              'red-subtle': 'rgba(218, 2, 12, 0.08)',
              dark: '#0C0D0E',
              surface: '#141618',
              'surface-2': '#1B1E22',
            }
          },
          boxShadow: {
            'brand-glow': '0 4px 20px rgba(218, 2, 12, 0.35)',
            'card-hover': '0 18px 36px rgba(0, 0, 0, 0.1)',
          }
        }
      }
    }
  </script>

  <link rel="stylesheet" href="https://unpkg.com/lenis@1.3.26/dist/lenis.css">
  <link rel="stylesheet" href="{{ asset('assets/css/site.css') }}?v={{ @filemtime(public_path('assets/css/site.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/scroll-progress.css') }}">
  <link rel="stylesheet" href="{{ asset('assets/css/form-busy.css') }}?v={{ @filemtime(public_path('assets/css/form-busy.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/dialog.css') }}?v={{ @filemtime(public_path('assets/css/dialog.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/coach-photo.css') }}?v={{ @filemtime(public_path('assets/css/coach-photo.css')) ?: time() }}">
  <link rel="stylesheet" href="{{ asset('assets/css/coach-badges.css') }}?v={{ @filemtime(public_path('assets/css/coach-badges.css')) ?: time() }}">
  @stack('styles')
</head>
<body class="font-sans bg-white text-zinc-900 antialiased selection:bg-brand-red selection:text-white @yield('body_class')">
  @include('partials.scroll-ui')
  @hasSection('hide_preloader')
  @else
    @include('partials.preloader')
  @endif
  @include('partials.header')

  @if (session('error') || (session('success') && ! request()->routeIs('contact')))
    <div class="fixed inset-x-0 top-[4.75rem] z-[60] px-4">
      @if (session('error'))
        <div class="max-w-[720px] mx-auto rounded-[10px] border border-red-200 bg-red-50 px-4 py-3 text-[13px] text-red-800 shadow-sm" role="alert">{{ session('error') }}</div>
      @elseif (session('success'))
        <div class="max-w-[720px] mx-auto rounded-[10px] border border-emerald-200 bg-emerald-50 px-4 py-3 text-[13px] text-emerald-800 shadow-sm" role="status">{{ session('success') }}</div>
      @endif
    </div>
  @endif

  @yield('content')

  @hasSection('hide_footer')
  @else
    @include('partials.footer')
  @endif

  <script src="https://unpkg.com/lenis@1.3.26/dist/lenis.min.js"></script>
  <script src="{{ asset('assets/js/form-busy.js') }}?v={{ @filemtime(public_path('assets/js/form-busy.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/dialog.js') }}?v={{ @filemtime(public_path('assets/js/dialog.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/site.js') }}?v={{ @filemtime(public_path('assets/js/site.js')) ?: time() }}"></script>
  <script src="{{ asset('assets/js/scroll-progress.js') }}"></script>
  @stack('scripts')
</body>
</html>
