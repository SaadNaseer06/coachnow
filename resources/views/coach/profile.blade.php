@extends('layouts.coach')

@section('title', 'My Profile')
@section('page_title', 'My Profile')
@section('page_subtitle', 'Set up the details that appear on Find a Coach')

@section('topbar_actions')
  <a
    href="{{ $coach->id ? route('coach-profile', $coach) : route('find-a-coach') }}"
    class="admin-btn admin-btn-ghost coach-top-action"
    target="_blank"
    rel="noopener"
  >
    <span class="coach-top-action__full">Preview listing</span>
    <span class="coach-top-action__short">Preview</span>
  </a>
@endsection

@section('content')
@php
  $statusClass = match ($coach->status) {
    'active' => 'admin-badge-green',
    'pending' => 'admin-badge-amber',
    default => 'admin-badge-zinc',
  };
  $previewRate = $coach->rate !== null ? number_format((float) $coach->rate, 0) : '—';
@endphp

@if ($errors->any())
  <div class="admin-alert admin-alert--error" role="alert">
    <span class="admin-alert__icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><circle cx="12" cy="12" r="9"/><path d="M12 8v5M12 16h.01"/></svg>
    </span>
    <div class="admin-alert__body">
      <p class="admin-alert__label">Couldn’t save</p>
      <ul class="admin-alert__list">
        @foreach ($errors->all() as $error)
          <li>{{ $error }}</li>
        @endforeach
      </ul>
    </div>
  </div>
@endif

@if (session('status'))
  <div class="admin-alert admin-alert--success" role="status">
    <span class="admin-alert__icon" aria-hidden="true">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5"><path d="M20 6 9 17l-5-5"/></svg>
    </span>
    <div class="admin-alert__body">
      <p class="admin-alert__label">Saved</p>
      <p class="admin-alert__text">{{ session('status') }}</p>
    </div>
  </div>
@endif

<section class="admin-card coach-profile-banner" id="coachProfileBanner">
  <div class="coach-profile-banner__copy">
    <div class="coach-profile-banner__title-row">
      <h2>Listing status</h2>
      <span
        class="admin-badge {{ $statusClass }}"
        data-coach-status-badge
        data-status="{{ $coach->status }}"
      >{{ ucfirst($coach->status) }}</span>
    </div>
    @if ($coach->status === 'active')
      <p>You’re live on Find a Coach. Keep your photo, rate, and park up to date.</p>
    @elseif ($coach->status === 'paused')
      <p>Your listing is paused, so you’re hidden from Find a Coach. An admin can turn it back on.</p>
    @elseif (\App\Models\Coach::approvalRequired())
      @if ($isComplete)
        <p>Your profile looks ready. Waiting on admin approval before you appear in search.</p>
      @else
        <p>Complete the fields below so an admin can approve your listing. Still needed: {{ implode(', ', $missingFields) }}.</p>
      @endif
    @else
      <p>Complete the fields below and save to go live on Find a Coach. Still needed: {{ implode(', ', $missingFields) }}.</p>
    @endif
  </div>

  <aside class="coach-profile-preview" aria-label="Listing card preview">
    <x-coach-photo :coach="$coach" id="coachPhotoPreview" class="coach-profile-preview__photo" data-photo-adjust-frame />
    <div class="coach-profile-preview__meta">
      <strong id="coachPreviewName">{{ $coach->display_name ?: 'Your name' }}</strong>
      <span id="coachPreviewSpecialty">{{ $coach->roleLabel() }}</span>
      <span id="coachPreviewRate">${{ $previewRate }} / session</span>
    </div>
  </aside>
</section>

<form method="POST" action="{{ route('coach.profile.update') }}" enctype="multipart/form-data" class="admin-card coach-profile-card" id="coachProfileForm">
  @csrf
  @method('PUT')

  <div class="admin-card-header">
    <div>
      <h2>Public profile</h2>
      <p>This is what athletes see on your Find a Coach card</p>
    </div>
  </div>

  <div class="admin-form-grid coach-profile-form">
    <div class="admin-field admin-field--full">
      <span>Profile photo</span>
      <div class="coach-photo-upload">
        <label class="coach-photo-upload__btn">
          <input id="coachPhotoInput" type="file" name="photo" accept="image/jpeg,image/png,image/webp" hidden>
          Upload photo
        </label>
        <div class="coach-photo-upload__copy">
          <p class="coach-photo-upload__hint">JPG, PNG, or WebP · max 4MB · then zoom and move it below</p>
          <p class="coach-photo-upload__file" id="coachPhotoFileName" hidden></p>
        </div>
        @if ($coach->photo_path && ! str_starts_with((string) $coach->photo_path, 'assets/Rectangle'))
          <label class="coach-photo-upload__remove">
            <input type="checkbox" name="remove_photo" value="1" @checked(old('remove_photo')) data-photo-remove>
            Remove current photo
          </label>
        @endif
      </div>

      @php
        $hasPhoto = $coach->photo_path && ! str_starts_with((string) $coach->photo_path, 'assets/Rectangle');
        $frame = $coach->photoFrame();
      @endphp
      <div class="coach-photo-adjust" data-photo-adjust
        data-default-x="{{ \App\Models\Coach::PHOTO_FOCUS_DEFAULT_X }}" data-default-y="{{ \App\Models\Coach::PHOTO_FOCUS_DEFAULT_Y }}"
        @unless ($hasPhoto) hidden @endunless>
        <div class="coach-photo-adjust__head">
          <p class="coach-photo-adjust__title">Adjust how your photo looks</p>
          <p class="coach-photo-adjust__hint">Drag any preview to move your photo. Use the slider to zoom out (show more) or in. Families see it like this on Find a Coach and on your profile page.</p>
        </div>
        <div class="coach-photo-adjust__previews">
          <figure class="coach-photo-adjust__preview">
            <x-coach-photo :coach="$coach" alt="Find a Coach on computers preview" class="coach-photo-adjust__frame coach-photo-adjust__frame--card" data-photo-adjust-frame tabindex="0" aria-label="Find a Coach on computers preview. Drag, or use the arrow keys, to move your photo." />
            <figcaption>Find a Coach on computers</figcaption>
          </figure>
          <figure class="coach-photo-adjust__preview">
            <x-coach-photo :coach="$coach" alt="Phones preview" class="coach-photo-adjust__frame coach-photo-adjust__frame--phone" data-photo-adjust-frame tabindex="0" aria-label="Phones preview. Drag, or use the arrow keys, to move your photo." />
            <figcaption>On phones (Find a Coach and profile)</figcaption>
          </figure>
          <figure class="coach-photo-adjust__preview">
            <x-coach-photo :coach="$coach" alt="Profile page on computers preview" class="coach-photo-adjust__frame coach-photo-adjust__frame--profile" data-photo-adjust-frame tabindex="0" aria-label="Profile page on computers preview. Drag, or use the arrow keys, to move your photo." />
            <figcaption>Profile page on computers</figcaption>
          </figure>
        </div>
        <div class="coach-photo-adjust__controls">
          <label class="coach-photo-adjust__zoom">
            <span>Zoom</span>
            <span class="coach-photo-adjust__zoom-end" aria-hidden="true">−</span>
            <input type="range" min="{{ \App\Models\Coach::PHOTO_ZOOM_MIN }}" max="{{ \App\Models\Coach::PHOTO_ZOOM_MAX }}" step="0.01" value="{{ old('photo_zoom', $frame['zoom']) }}" data-photo-zoom aria-label="Zoom">
            <span class="coach-photo-adjust__zoom-end" aria-hidden="true">+</span>
          </label>
          <button type="button" class="admin-btn admin-btn-ghost admin-btn-sm" data-photo-reset>Reset</button>
        </div>
        <input type="hidden" name="photo_zoom" value="{{ old('photo_zoom', $frame['zoom']) }}" data-photo-field="zoom">
        <input type="hidden" name="photo_focus_x" value="{{ old('photo_focus_x', $frame['x']) }}" data-photo-field="x">
        <input type="hidden" name="photo_focus_y" value="{{ old('photo_focus_y', $frame['y']) }}" data-photo-field="y">
      </div>
    </div>

    <label class="admin-field">
      <span>Display name</span>
      <input
        class="admin-input"
        type="text"
        name="display_name"
        id="coachFieldDisplayName"
        value="{{ old('display_name', $coach->display_name) }}"
        required
        maxlength="120"
        placeholder="Coach Alex"
      >
    </label>

    <label class="admin-field">
      <span>Mobile phone</span>
      <input
        class="admin-input"
        type="tel"
        name="phone"
        value="{{ old('phone', $coach->user?->phone) }}"
        required
        maxlength="40"
        autocomplete="tel"
        placeholder="(951) 555-0100"
      >
      <span class="text-[12px] text-zinc-500">Families who book you get this number to call or text you.</span>
    </label>

    @if (config('coachnow.sms.coaches'))
      <label class="admin-field">
        <span>Text alerts</span>
        <span class="flex items-start gap-2.5 text-[13px] text-zinc-600">
          <input type="hidden" name="sms_opt_in" value="0">
          <input type="checkbox" name="sms_opt_in" value="1" class="mt-1" style="accent-color:#da020c" @checked(old('sms_opt_in', $coach->user?->sms_opt_in))>
          <span>Text me new bookings, cancellations and a reminder 24 hours before each session. Msg &amp; data rates may apply. Reply HELP for help, STOP to opt out.</span>
        </span>
      </label>
    @endif

    @php
      $selectedSports = collect(old('sports', $coach->sportsList()));
      $selectedSpecialties = collect(old('specialties', $coach->specialtiesList()));
      $specialtyChoices = collect(\App\Models\Coach::SPECIALTY_OPTIONS)
        ->merge($selectedSpecialties)
        ->unique()
        ->values();
    @endphp

    <div class="admin-field admin-field--full">
      <span>Sports <span style="font-weight:400;color:#6b6560">(select all that apply)</span></span>
      <div class="coach-multi-check" id="coachFieldSport">
        @foreach (\App\Models\User::SPORTS as $sport)
          <label class="coach-multi-check__item">
            <input type="checkbox" name="sports[]" value="{{ $sport }}" @checked($selectedSports->contains($sport))>
            <span>{{ $sport }}</span>
          </label>
        @endforeach
      </div>
    </div>

    <div class="admin-field admin-field--full">
      <span>Training services you offer <span style="font-weight:400;color:#6b6560">(parents choose from these on Book Now)</span></span>
      <div class="coach-multi-check" id="coachFieldSpecialty">
        @foreach ($specialtyChoices as $specialty)
          <label class="coach-multi-check__item">
            <input type="checkbox" name="specialties[]" value="{{ $specialty }}" @checked($selectedSpecialties->contains($specialty))>
            <span>{{ $specialty }}</span>
          </label>
        @endforeach
      </div>
    </div>

    <label class="admin-field admin-field--full">
      <span>Other services <span style="font-weight:400;color:#6b6560">(optional, comma separated)</span></span>
      <input class="admin-input" type="text" name="custom_services" maxlength="300"
        value="{{ old('custom_services', implode(', ', $coach->customServicesList())) }}"
        placeholder="e.g. Goalkeeper Training, Strength & Conditioning">
    </label>

    <label class="admin-field">
      <span>Experience</span>
      <select class="admin-select" name="experience" required>
        <option value="">Select experience…</option>
        @foreach ($experienceOptions as $option)
          <option value="{{ $option }}" @selected(old('experience', $coach->experience) === $option)>{{ $option }}</option>
        @endforeach
      </select>
    </label>

    <label class="admin-field">
      <span>Ages you train</span>
      <select class="admin-select" name="ages" required>
        <option value="">Select ages…</option>
        @foreach ($ageOptions as $option)
          {{-- Older profiles saved "Ages 8–14" with an en dash. --}}
          <option value="{{ $option }}" @selected(str_replace('–', '-', (string) old('ages', $coach->ages)) === $option)>{{ $option }}</option>
        @endforeach
      </select>
    </label>

    @php
      $selectedTowns = collect(old('towns', $coach->towns->pluck('id')->all()))->map(fn ($id) => (int) $id);
    @endphp
    <div class="admin-field admin-field--full">
      <span>Towns you coach in <span style="font-weight:400;color:#6b6560">(select all that apply)</span></span>
      <div class="coach-multi-check" id="coachFieldTowns">
        @foreach ($towns as $town)
          <label class="coach-multi-check__item">
            <input type="checkbox" name="towns[]" value="{{ $town->id }}" @checked($selectedTowns->contains($town->id))>
            <span>{{ $town->name }}</span>
          </label>
        @endforeach
      </div>
      <span class="text-[12px] text-zinc-500">Families pick a town to find coaches. You set the exact field or address on each session in My Schedule.</span>
    </div>

    <label class="admin-field">
      <span>Rate ($ / session)</span>
      <input
        class="admin-input"
        type="number"
        name="rate"
        id="coachFieldRate"
        value="{{ old('rate', $coach->rate !== null ? (int) $coach->rate : '') }}"
        required
        min="0"
        max="9999"
        step="1"
        placeholder="60"
      >
    </label>

    <label class="admin-field">
      <span>Group rate ($ / player)</span>
      <input
        class="admin-input"
        type="number"
        name="group_rate"
        value="{{ old('group_rate', $coach->group_rate !== null ? (int) $coach->group_rate : '') }}"
        min="0"
        max="9999"
        step="1"
        placeholder="Leave blank to offer 1-on-1 only"
      >
    </label>

    <label class="admin-field">
      <span>Max group size</span>
      <input
        class="admin-input"
        type="number"
        name="max_group_size"
        value="{{ old('max_group_size', $coach->max_group_size ?? 6) }}"
        min="2"
        max="30"
        step="1"
      >
    </label>
    <label class="admin-field">
      <span>Buffer between sessions</span>
      <select class="admin-select" name="buffer_minutes">
        @foreach ([0 => 'No buffer — back-to-back', 5 => '5 minutes', 10 => '10 minutes', 15 => '15 minutes', 20 => '20 minutes', 30 => '30 minutes'] as $mins => $label)
          <option value="{{ $mins }}" @selected((int) old('buffer_minutes', $coach->buffer_minutes ?? 0) === $mins)>{{ $label }}</option>
        @endforeach
      </select>
    </label>

    <p class="admin-field admin-field--full" style="margin:-4px 0 0;font-size:12px;color:#71717a">
      With a group rate set, parents can book a <strong>private</strong> group for 2+ players on any open time. Open spare spots to the public later from Manage session.
    </p>

    <label class="admin-field admin-field--full" id="how-families-pay">
      <span>How families pay you</span>
      <textarea class="admin-input admin-textarea" name="payment_instructions" rows="2" maxlength="500" placeholder="e.g. Venmo @your-name or cash at the session">{{ old('payment_instructions', $coach->payment_instructions) }}</textarea>
      <span class="text-[12px] text-zinc-500">Families pay you directly for sessions, and you handle any refunds. They see this after they book. Only share what you’re happy for families to have, like a Venmo or Zelle name.</span>
    </label>

    <label class="admin-field admin-field--full">
      <span>Bio</span>
      <textarea class="admin-input admin-textarea" name="bio" rows="4" maxlength="2000" placeholder="Short intro for athletes and parents">{{ old('bio', $coach->bio) }}</textarea>
    </label>

    <label class="admin-field admin-field--full">
      <span>Languages spoken</span>
      <input class="admin-input" type="text" name="languages_spoken" value="{{ old('languages_spoken', $coach->languages_spoken) }}" maxlength="255" placeholder="English, Spanish">
    </label>

    <label class="admin-field admin-field--full">
      <span>Coaching philosophy</span>
      <textarea class="admin-input admin-textarea" name="coaching_philosophy" rows="4" maxlength="5000" placeholder="What you believe about training and player development">{{ old('coaching_philosophy', $coach->coaching_philosophy) }}</textarea>
    </label>

    <div class="admin-field admin-field--full">
      <span>Credentials</span>
      <div style="display:grid;gap:10px;margin-top:6px">
        @php
          $creds = collect($coach->credentialList());
          $hasCpr = $creds->contains(fn ($c) => $c['type'] === 'cpr');
          $hasIns = $creds->contains(fn ($c) => $c['type'] === 'insurance');
          $license = $creds->firstWhere('type', 'license')['label'] ?? '';
          $other = $creds->firstWhere('type', 'other')['label'] ?? '';
        @endphp
        <label class="coach-photo-upload__remove" style="display:inline-flex;gap:8px;align-items:center">
          <input type="checkbox" name="cred_cpr" value="1" @checked(old('cred_cpr', $hasCpr))>
          CPR certification
        </label>
        <label class="coach-photo-upload__remove" style="display:inline-flex;gap:8px;align-items:center">
          <input type="checkbox" name="cred_insurance" value="1" @checked(old('cred_insurance', $hasIns))>
          Liability insurance
        </label>
        <input class="admin-input" type="text" name="cred_license" value="{{ old('cred_license', $license) }}" maxlength="160" placeholder="Coaching license (e.g. USSF D License)">
        <input class="admin-input" type="text" name="cred_other" value="{{ old('cred_other', $other) }}" maxlength="255" placeholder="Other credential (optional)">
      </div>
    </div>
  </div>

  <div class="coach-profile-actions">
    <p class="coach-profile-actions__note">
      @if ($coach->status === 'pending' && \App\Models\Coach::approvalRequired())
        Saving does not publish you. An admin still needs to approve.
      @elseif ($coach->status === 'pending')
        Once every required field is filled in, saving puts you live on Find a Coach.
      @elseif ($coach->status === 'paused')
        Your listing is paused. Saving keeps your changes, but you stay hidden until an admin turns it back on.
      @else
        Changes appear on Find a Coach after you save.
      @endif
    </p>
    <button type="submit" class="admin-btn admin-btn-primary" data-loading-text="Saving…">Save profile</button>
  </div>
</form>
@endsection

@push('scripts')
<script src="{{ asset('assets/js/coach-photo-adjust.js') }}?v={{ @filemtime(public_path('assets/js/coach-photo-adjust.js')) ?: time() }}" defer></script>
<script>
  (function () {
    const photoInput = document.getElementById('coachPhotoInput');
    const photoPreview = document.querySelector('#coachPhotoPreview .coach-photo-frame__img');
    const fileNameEl = document.getElementById('coachPhotoFileName');
    const nameInput = document.getElementById('coachFieldDisplayName');
    const specialtyRoot = document.getElementById('coachFieldSpecialty');
    const sportRoot = document.getElementById('coachFieldSport');
    const rateInput = document.getElementById('coachFieldRate');
    const previewName = document.getElementById('coachPreviewName');
    const previewSpecialty = document.getElementById('coachPreviewSpecialty');
    const previewRate = document.getElementById('coachPreviewRate');

    const checkedValues = (root) =>
      Array.from(root?.querySelectorAll('input[type="checkbox"]:checked') || []).map((el) => el.value);

    const syncPreview = () => {
      if (previewName && nameInput) {
        previewName.textContent = nameInput.value.trim() || 'Your name';
        if (photoPreview) photoPreview.alt = nameInput.value.trim() || 'Profile photo';
      }

      if (previewSpecialty) {
        const specialties = checkedValues(specialtyRoot);
        const sports = checkedValues(sportRoot);
        previewSpecialty.textContent =
          specialties[0] || (sports[0] ? sports[0] + ' coach' : 'Specialty');
      }

      if (previewRate && rateInput) {
        const raw = rateInput.value.trim();
        const amount = raw === '' || Number.isNaN(Number(raw)) ? '—' : String(Math.round(Number(raw)));
        previewRate.textContent = '$' + amount + ' / session';
      }
    };

    [nameInput, rateInput].forEach((el) => {
      if (!el) return;
      el.addEventListener('input', syncPreview);
      el.addEventListener('change', syncPreview);
    });
    [specialtyRoot, sportRoot].forEach((root) => {
      root?.addEventListener('change', syncPreview);
    });

    if (photoInput && photoPreview) {
      photoInput.addEventListener('change', () => {
        const file = photoInput.files && photoInput.files[0];
        if (!file) {
          if (fileNameEl) {
            fileNameEl.hidden = true;
            fileNameEl.textContent = '';
          }
          return;
        }

        if (fileNameEl) {
          fileNameEl.hidden = false;
          fileNameEl.textContent = file.name;
        }
      });
    }

    syncPreview();
  })();
</script>
@endpush
