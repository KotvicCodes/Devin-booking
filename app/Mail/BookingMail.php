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
    use Queueable, SerializesModels;

    /** A booking deleted before the queue got to it needs no e-mail and no crash report. */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public Booking $booking) {}

    abstract protected function title(): string;

    abstract protected function template(): string;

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
