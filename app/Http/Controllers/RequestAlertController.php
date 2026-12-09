<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A family's preferred area, and whether to hear about new requested group sessions there.
 * Anyone can choose an area (it fills in the request form); only members get the alerts.
 */
class RequestAlertController extends Controller
{
    public function update(Request $request): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        $data = $request->validateWithBag('requestAlerts', [
            'preferred_town_id' => ['nullable', 'integer', 'exists:towns,id'],
            'request_alerts' => ['nullable', 'boolean'],
        ]);

        $alerts = $request->boolean('request_alerts');
        $town = $data['preferred_town_id'] ?? null;

        if ($alerts && ! $town && $user->hasActiveSubscription()) {
            return back()->withErrors(['preferred_town_id' => 'Choose your area to get alerts.'], 'requestAlerts');
        }

        $user->forceFill([
            'preferred_town_id' => $town,
            'request_alerts' => $alerts,
        ])->save();

        if (! $user->hasActiveSubscription()) {
            return back()->with('success', 'Your area is saved. Become a member to get alerts about new requested sessions there.');
        }

        return back()->with('success', $alerts
            ? 'Training alerts are on. We’ll email you'.($user->wantsTexts() ? ' and text you' : '').' when a family requests a group session in your area.'
            : 'Training alerts are off.');
    }
}
