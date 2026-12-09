<?php

namespace App\Mail;

use App\Models\SessionRequest;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Member benefit: a family requested a group session in this member's area, so they can join early. */
class RequestedSessionAlertMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public SessionRequest $session,
        public User $member,
        public string $areaName,
    ) {}

    public function envelope(): Envelope
    {
        $sport = trim((string) $this->session->sport);

        return new Envelope(
            subject: 'New requested '.($sport !== '' ? $sport.' ' : '').'group session in '.$this->areaName.': '.$this->session->whenLabel(),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.requested-session-alert',
            with: [
                'session' => $this->session,
                'areaName' => $this->areaName,
                'joinUrl' => route('open-session-request', $this->session->reference, absolute: true),
                'settingsUrl' => route('player-dashboard', absolute: true).'#training-alerts',
            ],
        );
    }
}
