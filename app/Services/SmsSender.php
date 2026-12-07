<?php

namespace App\Services;

use App\Models\TextMessage;
use App\Models\User;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends one text through Twilio, or only records it while SMS_DRIVER=log (test mode).
 * Never throws: a failed text must not stop a booking or a cancellation.
 */
class SmsSender
{
    /** Twilio: the person replied STOP, so the number is blocked for us. */
    private const UNSUBSCRIBED = 21610;

    public function send(?User $user, string $to, string $body, string $kind): TextMessage
    {
        $body = self::plain($body);
        $record = new TextMessage([
            'user_id' => $user?->id,
            'kind' => $kind,
            'to' => $to,
            'body' => $body,
            'status' => TextMessage::LOGGED,
        ]);

        if (config('coachnow.sms.driver') !== 'twilio') {
            $record->save();

            return $record;
        }

        try {
            $response = Http::asForm()
                ->withBasicAuth(...$this->credentials())
                ->connectTimeout(5)
                ->timeout(10)
                ->post($this->endpoint(), $this->payload($to, $body));

            if ($response->successful()) {
                $record->fill(['status' => TextMessage::SENT, 'provider_sid' => $response->json('sid')]);
            } else {
                $code = (int) $response->json('code');
                $record->fill([
                    'status' => TextMessage::FAILED,
                    'error' => mb_substr(trim($code.' '.$response->json('message', $response->status())), 0, 255),
                ]);

                // They texted STOP: respect it here too, so the site shows texts as off.
                if ($code === self::UNSUBSCRIBED && $user) {
                    $user->forceFill(['sms_opt_in' => false])->save();
                }
            }
        } catch (Throwable $e) {
            $record->fill(['status' => TextMessage::FAILED, 'error' => mb_substr($e->getMessage(), 0, 255)]);
        }

        if ($record->status === TextMessage::FAILED) {
            Log::warning('Text send failed: '.$record->error, ['kind' => $kind, 'user_id' => $user?->id]);
        }

        $record->save();

        return $record;
    }

    public static function isConfigured(): bool
    {
        $twilio = config('services.twilio');

        return filled($twilio['account_sid'] ?? null)
            && (filled($twilio['auth_token'] ?? null) || (filled($twilio['api_key'] ?? null) && filled($twilio['api_secret'] ?? null)))
            && (filled($twilio['from'] ?? null) || filled($twilio['messaging_service_sid'] ?? null));
    }

    /**
     * Plain characters only: one curly quote or dash makes a carrier bill the text as
     * Unicode, which fits 70 characters per part instead of 160.
     */
    public static function plain(string $text): string
    {
        $text = strtr($text, [
            "\u{2018}" => "'", "\u{2019}" => "'", "\u{201C}" => '"', "\u{201D}" => '"',
            "\u{2013}" => '-', "\u{2014}" => '-', "\u{2026}" => '...', "\u{00B7}" => '-', "\u{00A0}" => ' ',
        ]);

        return trim(preg_replace('/[ \t]+/', ' ', Str::ascii($text)));
    }

    /** @return array{0:string,1:string} */
    private function credentials(): array
    {
        $twilio = config('services.twilio');

        return filled($twilio['api_key'] ?? null)
            ? [(string) $twilio['api_key'], (string) $twilio['api_secret']]
            : [(string) $twilio['account_sid'], (string) $twilio['auth_token']];
    }

    private function endpoint(): string
    {
        return 'https://api.twilio.com/2010-04-01/Accounts/'.config('services.twilio.account_sid').'/Messages.json';
    }

    /** @return array<string,string> */
    private function payload(string $to, string $body): array
    {
        $service = config('services.twilio.messaging_service_sid');

        return array_filter([
            'To' => $to,
            'Body' => $body,
            'MessagingServiceSid' => $service ?: null,
            'From' => $service ? null : config('services.twilio.from'),
        ]);
    }
}
