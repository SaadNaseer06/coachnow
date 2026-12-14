<x-mail::message>
# New {{ $kind }} signed up

**{{ $user->name }}** just created a {{ $kind }} account on {{ config('app.name') }}.

- Signed up: {{ $joinedAt ?: '—' }}
- Sport: {{ $user->sport ?: '—' }}
- Email: {{ $user->email }}
- Phone: {{ $user->phone ?: '—' }}
@if ($trialEnds)
- Free trial: full Family membership until {{ $trialEnds }}
@endif

<x-mail::button :url="$adminUrl">
Open in admin
</x-mail::button>

You get this email for every new player and coach sign-up.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
