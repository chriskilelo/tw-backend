<?php

namespace App\Mail\Concerns;

use Symfony\Component\Mime\Email;

/**
 * Embeds the Republic of Kenya crest that the email header shows as `cid:tw-crest`. An embedded
 * image shows without the mail client loading anything from TradeWatch, which most clients block
 * by default and which a server on the government network couldn't serve to them anyway.
 *
 * Runs in build(), at send time: a queued mailable is serialised before it is sent, and a
 * callback registered in the constructor would not survive that.
 */
trait EmbedsCrest
{
    public function build(): void
    {
        $this->withSymfonyMessage(function (Email $message): void {
            $message->embedFromPath(resource_path('images/email-crest.png'), 'tw-crest', 'image/png');
        });
    }
}
