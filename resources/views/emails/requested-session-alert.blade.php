<x-mail::message>
# New requested session in {{ $areaName }}

A family just requested a{{ filled($session->sport) ? ' '.$session->sport : '' }} group session in your area and is looking for more players. You're hearing first because you're a CoachNear member.

- Session type: {{ $session->session_type }}
@if (filled($session->sport))
- Sport: {{ $session->sport }}
@endif
@if ($session->timeWindowLabel() !== '')
- Date: {{ $session->session_date?->format('D, M j') }}
- Time window: {{ $session->timeWindowLabel() }}
@else
- Date and time: {{ $session->whenLabel() ?: 'To be agreed' }}
@endif
- Area: {{ $areaName }} (the coach confirms the field)
@if (filled($session->age_range))
- Ages: {{ $session->age_range }}
@endif
@if ($session->max_players)
- Players: {{ $session->min_players && $session->min_players !== $session->max_players ? $session->min_players.'–'.$session->max_players : 'up to '.$session->max_players }}
@endif
@if ($session->priceLabel())
- Budget: {{ $session->priceLabel() }}, paid directly to the coach
@endif

<x-mail::button :url="$joinUrl">
View and join
</x-mail::button>

Joining is free. Once a coach accepts, they confirm the field and start time and you arrange payment with them directly.

You can change your area or turn these alerts off on your [player dashboard]({{ $settingsUrl }}).

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
