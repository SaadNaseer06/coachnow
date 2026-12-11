<?php

namespace App\Mail;

use App\Models\Booking;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Parent receipt for one checkout (1-on-1, private group, or joining a public group).
 */
class BookingConfirmedMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  list<Booking>  $bookings
     */
    public function __construct(public array $bookings, public string $kind) {}

    public function envelope(): Envelope
    {
        $first = $this->bookings[0];

        return new Envelope(
            subject: 'You’re booked with '.($first->coach?->display_name ?? 'your coach').' — '.$first->session_date?->format('D, M j'),
        );
    }

    public function content(): Content
    {
        $first = $this->bookings[0];

        return new Content(
            markdown: 'emails.booking-confirmed',
            with: [
                'first' => $first,
                'kindLabel' => self::kindLabel($this->kind, $first),
                'players' => array_values(array_unique(array_map(fn (Booking $b) => $b->athlete_name, $this->bookings))),
                // Several dates in one checkout (multi-date or weekly series).
                'sessions' => array_values(array_unique(array_map(fn (Booking $b) => $b->whenLabel(), $this->bookings))),
                'isSeries' => (bool) ($this->bookings[0]->series_id ?? null),
                'dueToCoach' => array_sum(array_map(fn (Booking $b) => (float) $b->amount, $this->bookings)),
                'feePaid' => array_sum(array_map(fn (Booking $b) => $b->fee_status === 'paid' ? (float) $b->platform_fee_amount : 0.0, $this->bookings)),
                'feeWaived' => $first->fee_status === 'waived',
                'feeOffer' => $first->fee_status === 'offer' ? (User::feeWaiverLine() ?? 'CoachNear booking fee waived') : null,
                'contact' => $first->coach?->contactForFamilies(),
                'dashboardUrl' => route('player-dashboard', absolute: true),
            ],
        );
    }

    /**
     * What was booked, in the words the parent picked: "Speed & Agility", "Private training (1-on-1)",
     * "Small Group (open group)". Used in both the parent's and the coach's email.
     */
    public static function kindLabel(string $kind, ?Booking $first = null): string
    {
        $type = trim((string) ($first?->groupSession?->session_type ?: $first?->session_type));

        return match ($kind) {
            'group_join' => $type !== '' ? $type.' (open group)' : 'Open group session',
            'private_group' => 'Private group',
            default => $type === '' || $type === 'Private 1-on-1' ? 'Private training (1-on-1)' : $type,
        };
    }
}
