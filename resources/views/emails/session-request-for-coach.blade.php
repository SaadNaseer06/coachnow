<x-mail::message>
# New coach request

@if ($sentToYou)
A family sent this request to you, {{ $coachName }}.
@else
A family near you is looking for a coach{{ filled($session->sport) ? ' for '.$session->sport : '' }}.
@endif

- Session type: {{ $session->session_type }}
@if (filled($session->sport))
- Sport: {{ $session->sport }}
@endif
@if ($session->timeWindowLabel() !== '')
- Date: {{ $session->session_date?->format('D, M j') }}
- Time window: {{ $session->timeWindowLabel() }}, preferred start {{ $session->session_time ? \Illuminate\Support\Carbon::parse($session->session_time)->format('g:i A') : 'any time' }}
@else
- Date and time: {{ $session->whenLabel() ?: 'To be agreed' }}
@endif
- {{ $session->location_id ? 'Location' : 'Area' }}: {{ $locationLabel }}
@if (filled($session->age_range))
- Ages: {{ $session->age_range }}
@endif
@if ($session->max_players)
- Players: {{ $session->min_players && $session->min_players !== $session->max_players ? $session->min_players.'–'.$session->max_players : 'up to '.$session->max_players }}
@endif
@if ($session->priceLabel())
- Budget: {{ $session->priceLabel() }}
@endif
@if ($session->know_by_at)
- Accept by: {{ $session->know_by_at->format('D, M j · g:i A') }}
@endif
- Reference: {{ $session->reference }}

<x-mail::button :url="$acceptUrl">
View and accept the request
</x-mail::button>

The first coach to accept hosts the session.@unless ($session->location_id) When you accept, you choose the field and confirm the start time.@endunless The family’s contact details are shared once you accept.

@unless ($sentToYou)
You’re getting this because you coach {{ filled($session->sport) ? $session->sport : 'this sport' }}{{ $townName ? ' in '.$townName : ' nearby' }} on CoachNear.
@endunless

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
