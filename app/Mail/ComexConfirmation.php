<?php

namespace App\Mail;

use App\Models\ComexExaminee;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells an examinee their COMEX date is confirmed, once their official
 * receipt is recorded. The wording is the legacy ERIS email's.
 */
class ComexConfirmation extends Mailable
{
    public function __construct(public ComexExaminee $examinee) {}

    public function envelope(): Envelope
    {
        $schedule = $this->examinee->schedule;

        return new Envelope(subject: "Confirmation of Your COMEX Schedule [{$schedule->exam_type->label()} - {$schedule->exam_date->format('F j, Y')}]");
    }

    public function content(): Content
    {
        return new Content(view: 'mail.comex-confirmation');
    }
}
