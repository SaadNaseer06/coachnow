<x-mail::message>
# Coach request submitted

Your request **{{ $session->reference }}** is live and coaches nearby have been notified.

- {{ $session->location_id ? 'Location' : 'Area' }}: {{ \App\Mail\SessionRequestForCoachMail::locationLabel($session) }}
@if ($session->timeWindowLabel() !== '')
- When: {{ optional($session->session_date)->format('D, M j') }}, {{ $session->timeWindowLabel() }} @if ($session->session_time) (you’d prefer {{ \Illuminate\Support\Carbon::parse($session->session_time)->format('g:i A') }})@endif
@else
- When: {{ $session->whenLabel() }}
@endif
- Type: {{ $session->session_type }}

@unless ($session->location_id)
The coach who accepts chooses the field and confirms the start time within your window. We’ll email you both as soon as they do.
@endunless
@if ($session->isGroupRequest())

Your group session is listed on Training Near You, so other families can join you. Joining is free.
@endif

<x-mail::button :url="$dashboardUrl">
View on dashboard
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
