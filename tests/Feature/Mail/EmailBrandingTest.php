<?php

use App\Mail\AccountActivationMail;
use App\Mail\NotificationMail;
use App\Mail\PasswordResetMail;
use Illuminate\Mail\Mailable;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mime\Email;

/**
 * Every TradeWatch email carries the TradeWatch name and the Republic of Kenya crest (embedded
 * in the message, so it shows without loading anything from a server), never the framework's
 * default Laravel branding.
 */
function sentEmail(Mailable $mailable): Email
{
    config(['app.name' => 'TradeWatch', 'mail.default' => 'array']);
    Mail::to('someone@example.test')->sendNow($mailable);

    /** @var Email $email */
    $email = app('mailer')->getSymfonyTransport()->messages()->last()->getOriginalMessage();

    return $email;
}

it('TC-DES-008: every email is TradeWatch-branded with the crest embedded, never Laravel-branded', function (Closure $makeMailable) {
    $email = sentEmail($makeMailable());
    $html = $email->getHtmlBody();

    $inline = collect($email->getAttachments())->filter(fn ($part): bool => $part->getDisposition() === 'inline');

    expect($html)->toContain('cid:tw-crest')
        ->and($html)->toContain('TradeWatch')
        ->and($html)->toContain('State Department for Trade')
        ->and($html)->not->toContain('Laravel')
        ->and($email->getTextBody())->not->toContain('Laravel')
        ->and($inline)->toHaveCount(1)
        ->and($inline->first()->getFilename())->toBe('tw-crest');
})->with([
    'password reset' => [fn () => new PasswordResetMail('someone@example.test', 'reset-token')],
    'account activation' => [fn () => new AccountActivationMail('someone@example.test', 'activation-token', 'A System Administrator')],
    'notification' => [fn () => new NotificationMail('A quarterly report was submitted — TradeWatch', 'Berlin submitted its Q1 2026 report.', '/reports/1')],
]);
