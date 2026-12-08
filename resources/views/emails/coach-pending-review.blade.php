<x-mail::message>
@if ($live)
# New coach live on Find a Coach

**{{ $coach->display_name }}** finished their profile and is now live on Find a Coach. Families can find and book them.
@elseif ($approvalRequired)
# New coach application

**{{ $coach->display_name }}** just registered and is waiting for review.
@else
# New coach signed up

**{{ $coach->display_name }}** just registered. They go live on Find a Coach automatically once their profile is complete.
@endif

- Sports: {{ $coach->sportsLabel() ?: ($coach->sport ?: '—') }}
@if ($coach->towns->isNotEmpty())
- Towns: {{ $coach->towns->pluck('name')->implode(', ') }}
@endif
- Experience: {{ $coach->experience ?: '—' }}
- Email: {{ $coach->user?->email ?: '—' }}

<x-mail::button :url="$adminUrl">
{{ $approvalRequired && ! $live ? 'Review in admin' : 'Open in admin' }}
</x-mail::button>

@unless ($approvalRequired)
If you have any concerns about a coach, you can pause them from the Coaches page in admin. That hides their profile from Find a Coach straight away.
@endunless

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
