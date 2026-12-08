<?php

namespace App\Mail;

use App\Models\Coach;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Tells the admin about a new coach: when they sign up, and (with approval off) when they go live.
 */
class CoachPendingReviewMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Coach $coach, public bool $live = false) {}

    public function envelope(): Envelope
    {
        $subject = match (true) {
            $this->live => 'New coach live on Find a Coach: ',
            Coach::approvalRequired() => 'New coach application: ',
            default => 'New coach signed up: ',
        };

        return new Envelope(subject: $subject.$this->coach->display_name);
    }

    public function content(): Content
    {
        $this->coach->loadMissing(['user', 'towns']);

        return new Content(
            markdown: 'emails.coach-pending-review',
            with: [
                'coach' => $this->coach,
                'live' => $this->live,
                'approvalRequired' => Coach::approvalRequired(),
                'adminUrl' => route('admin.coaches', ['q' => $this->coach->display_name], absolute: true),
            ],
        );
    }
}
