<x-mail::message>
# Welcome to CoachNear, {{ $name }}

@if ($role === 'coach')
Thanks for joining as a **coach**. Finish your profile and families nearby can find and book you.
@else
Thanks for joining as a **{{ $role }}**. You're all set to start finding coaches, booking sessions, and building your training plan.
@endif
@if ($coachTrialEnds ?? null)

You have Full Access free until **{{ $coachTrialEnds }}**: your Find a Coach profile, bookings, Open Group Sessions, player reports and Request a Coach. Before then, choose Standard or Full Access on your dashboard to stay on Find a Coach.
@endif
@if ($trialEnds ?? null)

Your free trial includes the full Family membership until **{{ $trialEnds }}**: Open Group Sessions, coach reports and text alerts, with nothing to pay.
@endif

<x-mail::button :url="$dashboardUrl">
Open your dashboard
</x-mail::button>

If you didn’t create this account, you can ignore this email.

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
