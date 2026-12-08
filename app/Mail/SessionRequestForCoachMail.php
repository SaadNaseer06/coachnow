<?php

namespace App\Mail;

use App\Models\Coach;
use App\Models\SessionRequest;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A family posted a session request this coach can take: sport and town match, or sent to them. */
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
            subject: 'New '.($sport !== '' ? $sport.' ' : '').'session request: '.$this->session->whenLabel(),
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

    /** "Sommers Bend · Temecula": the park plus the city or address when it adds something. */
    public static function locationLabel(SessionRequest $session): string
    {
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
