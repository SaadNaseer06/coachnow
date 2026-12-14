<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Lee, Dec 15: an email to the owner for every new player (family) or coach sign-up.
 */
class NewSignupMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public User $user) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: ($this->user->isCoach() ? 'New coach' : 'New player').' signed up: '.$this->user->name);
    }

    public function content(): Content
    {
        $isCoach = $this->user->isCoach();

        return new Content(
            markdown: 'emails.new-signup',
            with: [
                'user' => $this->user,
                'isCoach' => $isCoach,
                'kind' => $isCoach ? 'coach' : 'player',
                'joinedAt' => $this->user->created_at?->copy()->setTimezone(config('app.timezone'))->format('D, M j, Y \a\t g:i A'),
                'trialEnds' => $isCoach ? null : $this->user->trial_ends_at?->format('M j, Y'),
                'adminUrl' => route($isCoach ? 'admin.coaches' : 'admin.athletes', ['q' => $this->user->email], absolute: true),
            ],
        );
    }
}
