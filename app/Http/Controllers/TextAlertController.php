<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Rules\PhoneNumber;
use App\Services\TextAlerts;
use Closure;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** Parents (and coaches, when switched on) turn booking texts on or off and keep their mobile number up to date. */
class TextAlertController extends Controller
{
    public function update(Request $request, TextAlerts $texts): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $optIn = $request->boolean('sms_opt_in');

        $data = $request->validateWithBag('textAlerts', [
            'phone' => [
                $optIn ? 'required' : 'nullable',
                'string',
                'max:30',
                new PhoneNumber,
                function (string $attribute, mixed $value, Closure $fail) use ($optIn) {
                    if ($optIn && filled($value) && User::textableNumber((string) $value) === null) {
                        $fail('Texts can only go to US or Canadian mobile numbers.');
                    }
                },
            ],
            'sms_opt_in' => ['nullable', 'boolean'],
        ], [
            'phone.required' => 'Enter the mobile number for your texts.',
        ]);

        if ($optIn && ! $user->canGetTextAlerts()) {
            return back()->withErrors(['sms_opt_in' => 'Text alerts are part of the Family membership.'], 'textAlerts');
        }

        $turningOn = $optIn && ! $user->sms_opt_in;
        $user->forceFill([
            // Keep the number they had if they only switched texts off with an empty box.
            'phone' => filled($data['phone'] ?? null) ? trim((string) $data['phone']) : $user->phone,
            'sms_opt_in' => $optIn,
            'sms_opt_in_at' => $turningOn ? now() : $user->sms_opt_in_at,
        ])->save();

        if ($turningOn) {
            $texts->welcome($user);
        }

        // In test mode nothing is sent, so don't tell them to look out for a text.
        $live = config('coachnow.sms.driver') === 'twilio';

        return back()->with('success', $optIn
            ? ($turningOn ? ($live ? 'Text alerts are on. We just sent a confirmation text.' : 'Text alerts are on. You’ll get texts about your bookings.') : 'Your mobile number is saved.')
            : 'Text alerts are off. You’ll still get every update by email.');
    }
}
