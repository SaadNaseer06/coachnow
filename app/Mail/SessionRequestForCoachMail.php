<?php

namespace App\Mail;

use App\Models\Coach;
use App\Models\SessionRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A family asked for a coach and this coach can take it: sport and town match, or sent to them. */
class SessionRequestForCoachMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public SessionRequest $session,
        public Coach $coach,
        public ?string $townName = null,
    ) {}

    public function envelope(): Envelope
    {
        $sport = trim((string) $this->session->sport);

        return new Envelope(
            subject: 'New '.($sport !== '' ? $sport.' ' : '').'coach request: '.$this->session->whenLabel(),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.session-request-for-coach',
            with: [
                'session' => $this->session,
                'coachName' => $this->coach->display_name,
                'sentToYou' => $this->session->isTargeted(),
                'townName' => $this->townName,
                'locationLabel' => self::locationLabel($this->session),
                'acceptUrl' => self::acceptUrl($this->session),
            ],
        );
    }

    /**
     * "Sommers Bend · Temecula": the park plus the city or address when it adds something. A
     * request for an area with no field yet reads "Temecula area".
     */
    public static function locationLabel(SessionRequest $session): string
    {
        if ($session->town_id && ! $session->location_id) {
            return trim((string) ($session->town?->name ?: $session->location_city ?: $session->location_name)).' area';
        }

        $name = trim((string) ($session->location_name ?: $session->location?->name ?: 'Location to be confirmed'));
        $city = trim((string) ($session->location_city ?: $session->location?->area ?: ''));

        return $city !== '' && stripos($name, $city) === false ? $name.' · '.$city : $name;
    }

    /** The coach dashboard opens the requests list on this one, ready to accept. */
    public static function acceptUrl(SessionRequest $session): string
    {
        return route('coach.dashboard', ['requests' => 'open', 'request' => $session->reference], absolute: true);
    }
}
