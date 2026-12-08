{{--
  "Become a member" pop-up for Open Group Sessions. Include once per page. Any link or button
  with data-member-only opens it instead of going on; after checkout the family comes back to
  that link (or to data-member-return on the page).
--}}
@php
  $memberPrice = number_format((float) config('coachnow.subscription.price', 10), 0);
@endphp
@push('styles')
  <link rel="stylesheet" href="{{ asset('assets/css/membership-prompt.css') }}?v={{ @filemtime(public_path('assets/css/membership-prompt.css')) ?: time() }}">
@endpush
<dialog class="cn-member-dialog" aria-labelledby="memberPromptTitle" data-member-prompt>
  <div class="cn-member-dialog__inner" data-lenis-prevent>
    <button type="button" class="cn-member-dialog__close" data-member-prompt-close aria-label="Close">
      <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" aria-hidden="true"><path d="M18 6 6 18M6 6l12 12"/></svg>
    </button>
    <p class="cn-member-dialog__kicker">Family Membership · ${{ $memberPrice }}/month</p>
    <h2 id="memberPromptTitle" class="cn-member-dialog__title" tabindex="-1">Become a member to book</h2>
    <p class="cn-member-dialog__lead">Open Group Sessions are for Family members. Join for ${{ $memberPrice }} per month to book your spot.</p>
    <ul class="cn-member-dialog__perks">
      <li>Book Open Group Sessions near you</li>
      <li>Coach reports and skill progress</li>
      <li>Text alerts for bookings, reminders and changes</li>
    </ul>
    @include('partials.membership-terms')
    <form method="POST" action="{{ route('subscription.checkout') }}" class="cn-member-dialog__form">
      @csrf
      <input type="hidden" name="return_to" value="" data-member-prompt-return>
      <button type="submit" class="cn-member-dialog__cta">Become a member</button>
    </form>
    <button type="button" class="cn-member-dialog__later" data-member-prompt-close>Not now</button>
  </div>
</dialog>
@push('scripts')
  <script src="{{ asset('assets/js/membership-prompt.js') }}?v={{ @filemtime(public_path('assets/js/membership-prompt.js')) ?: time() }}"></script>
@endpush
