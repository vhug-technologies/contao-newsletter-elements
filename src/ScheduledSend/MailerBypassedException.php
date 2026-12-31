<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\ScheduledSend;

/**
 * Contao sent a mail of the scheduled send past the direct mailer, so it may sit in
 * the messenger queue. The message is stored as the error of the issue and starts
 * with PREFIX: by that the alert and "Continue send" know to warn.
 */
class MailerBypassedException extends \RuntimeException
{
    private const PREFIX = 'Contao did not use the direct mailer';

    public function __construct(string $email)
    {
        parent::__construct(\sprintf('%s for %s: the mail may be in the mail queue', self::PREFIX, $email));
    }

    public static function matches(string $error): bool
    {
        return str_starts_with($error, self::PREFIX);
    }
}
