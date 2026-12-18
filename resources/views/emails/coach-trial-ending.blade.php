<x-mail::message>
# Your free trial ends soon

Hi {{ $name }},

Your free trial ends on **{{ $trialEnds }}**. After that your profile is hidden from families until you choose a plan:

@foreach ($plans as $plan)
- **{{ $plan['name'] }}, {{ $plan['price'] }}**: {{ $plan['summary'] }}
@endforeach

Choose now and nothing is charged until your trial ends. You can switch or cancel anytime from your dashboard.

<x-mail::button :url="$dashboardUrl">
Choose a plan
</x-mail::button>

Thanks,<br>
{{ config('app.name') }}
</x-mail::message>
