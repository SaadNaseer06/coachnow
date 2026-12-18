<?php

namespace App\Mail;

use App\Models\Coach;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** A week before a coach's free trial ends: choose Standard or Full Access to stay on Find a Coach. */
class CoachTrialEndingMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public Coach $coach) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Your CoachNear free trial ends on '.$this->coach->trial_ends_at->format('F j'),
        );
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.coach-trial-ending',
            with: [
                'name' => $this->coach->display_name ?? $this->coach->user?->name ?? 'Coach',
                'trialEnds' => $this->coach->trial_ends_at->format('F j, Y'),
                'plans' => collect(Coach::PAID_PLANS)->map(fn (string $plan) => [
                    'name' => Coach::paidPlanName($plan),
                    'price' => Coach::paidPlanPrice($plan),
                    'summary' => (string) config('coachnow.coach_plans.'.$plan.'.summary'),
                ])->all(),
                'dashboardUrl' => route('coach.dashboard', absolute: true).'#plan',
            ],
        );
    }
}
