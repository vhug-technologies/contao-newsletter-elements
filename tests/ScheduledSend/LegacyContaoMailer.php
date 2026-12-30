<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\ScheduledSend;

use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\RawMessage;

/**
 * Stand-in with the constructor of Contao's mailer in 5.7 and 6.0.
 */
class LegacyContaoMailer implements MailerInterface
{
    public function __construct(
        private readonly MailerInterface $mailer,
        object $transports,
        RequestStack $requestStack,
        public readonly string|null $overrideFrom = null,
    ) {
    }

    public function send(RawMessage $message, Envelope|null $envelope = null): void
    {
        $this->mailer->send($message, $envelope);
    }
}
