<?php

namespace App\Mail;

use App\Mail\Concerns\EmbedsCrest;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * FR-AUTH-002: the token comes from the `activations` password broker, which
 * keeps its own token table and a 72-hour expiry (AC2). The new user sets
 * their first password through POST /api/v1/password/reset, from the
 * frontend's /activate page.
 */
class AccountActivationMail extends Mailable implements ShouldQueue
{
    use EmbedsCrest, Queueable, SerializesModels;

    /**
     * $createdBy is the FR-AUTH-025 sign-off of the administrator who created
     * the account, e.g. "Jane Doe — {display title}, {department}".
     */
    public function __construct(
        public readonly string $email,
        public readonly string $token,
        public readonly ?string $createdBy = null,
    ) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Activate your TradeWatch account');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.account-activation',
            with: [
                'activationUrl' => config('app.frontend_url', config('app.url')).'/activate?'.http_build_query([
                    'token' => $this->token,
                    'email' => $this->email,
                ]),
                'expiresInHours' => intdiv((int) config('auth.passwords.activations.expire'), 60),
                'createdBy' => $this->createdBy,
            ],
        );
    }
}
