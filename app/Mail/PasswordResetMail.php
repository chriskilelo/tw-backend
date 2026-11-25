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
 * FR-AUTH-011: the reset link is valid for 60 minutes
 * (config('auth.passwords.users.expire')).
 */
class PasswordResetMail extends Mailable implements ShouldQueue
{
    use EmbedsCrest, Queueable, SerializesModels;

    public function __construct(public readonly string $email, public readonly string $token) {}

    public function envelope(): Envelope
    {
        return new Envelope(subject: 'Reset your TradeWatch password');
    }

    public function content(): Content
    {
        return new Content(
            markdown: 'emails.password-reset',
            with: [
                'resetUrl' => config('app.frontend_url', config('app.url')).'/reset-password?'.http_build_query([
                    'token' => $this->token,
                    'email' => $this->email,
                ]),
                'expiresInMinutes' => config('auth.passwords.users.expire'),
            ],
        );
    }
}
