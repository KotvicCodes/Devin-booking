<?php

namespace App\Mail;

use App\Models\Booking;
use App\Settings\GeneralSettings;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/** Base of every e-mail to a guest: replies go to the cabin's contact address. */
abstract class BookingMail extends Mailable
{
    use Queueable, RetriesDelivery, SerializesModels;

    /** A booking deleted before the queue got to it needs no e-mail and no crash report. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Booking $booking) {}

    abstract protected function title(): string;

    abstract protected function template(): string;

    /**
     * Sends to the address the booking has now. A queued e-mail remembers the one it was created
     * with, so retrying it after an admin fixed a typo would fail again or reach a stranger.
     */
    public function send($mailer)
    {
        if (blank($this->booking->customer_email)) {
            return null;
        }

        $this->to = [];
        $this->to($this->booking->customer_email);

        return parent::send($mailer);
    }

    public function envelope(): Envelope
    {
        $contact = app(GeneralSettings::class)->contact_email;

        return new Envelope(
            subject: $this->title(),
            replyTo: $contact !== '' ? [new Address($contact)] : [],
        );
    }

    public function content(): Content
    {
        return new Content(view: $this->template(), with: ['title' => $this->title()]);
    }
}
