<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * "Approval needed" email sent to the approver holding the current stage.
 *
 * The button links to a secure signed confirmation page where the approver
 * can approve or reject WITHOUT logging in. Opening the link never decides
 * anything by itself (mail scanners prefetch links) — the decision happens
 * only when the approver submits the form on that page.
 */
class RequisitionApprovalMail extends Mailable
{
    public function __construct(
        public string $requisitionNumber,
        public string $title,
        public string $requesterName,
        public string $amount,
        public string $currency,
        public string $stageLabel,
        public string $confirmUrl,
        public string $expiresAt,
        public ?string $destination = null,
        public ?string $tripDate = null,
        public ?string $recipientPhone = null,
        public ?string $purpose = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: "Approval needed: {$this->requisitionNumber} — {$this->title}",
        );
    }

    public function content(): Content
    {
        return new Content(view: 'emails.requisition-approval', with: [
            'company' => \App\Support\Settings::company(),
            'requisitionNumber' => $this->requisitionNumber,
            'title' => $this->title,
            'requesterName' => $this->requesterName,
            'amount' => $this->amount,
            'currency' => $this->currency,
            'stageLabel' => $this->stageLabel,
            'confirmUrl' => $this->confirmUrl,
            'expiresAt' => $this->expiresAt,
            'destination' => $this->destination,
            'tripDate' => $this->tripDate,
            'recipientPhone' => $this->recipientPhone,
            'purpose' => $this->purpose,
        ]);
    }
}
