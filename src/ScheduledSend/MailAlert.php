<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\ScheduledSend;

use Contao\Config;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\StringUtil;
use Psr\Log\LoggerInterface;
use Symfony\Component\Mime\Email;

class MailAlert implements AlertInterface
{
    public function __construct(
        private readonly ContaoFramework $framework,
        private readonly SynchronousMailer $mailer,
        private readonly LoggerInterface $logger,
        private readonly array $sendConfig,
    ) {
    }

    public function failed(Issue $issue, int $done, int $total, string $error): void
    {
        $this->mail(
            'Newsletter send failed: '.$issue->subject,
                "The scheduled send of a newsletter has stopped and is not retried automatically.\n\n"
                ."Issue: $issue->subject (ID $issue->id)\n"
                ."Channel: $issue->channelTitle\n"
                .($issue->testOnly
                    ? 'Test send to: '.(implode(', ', $issue->testRecipients) ?: 'no test recipients')."\nSent: $done of $total\n"
                    : "Sent: $done of $total\n")
                ."Error: $error\n\n"
                .(MailerBypassedException::matches($error)
                    ? "Warning: this mail may be waiting in the mail queue and can still arrive. The recipient does not count as sent, so \"Continue send\" sends it again.\n\n"
                    : '')
                ."Fix the cause, then use \"Continue send\" in the newsletter back end.\n",
        );
    }

    public function approvalRemoved(array $issues): void
    {
        $list = array_map(static fn (Issue $issue): string => "- $issue->subject (ID $issue->id), channel $issue->channelTitle\n", $issues);

        $this->mail(
            'Newsletter not sent: approval removed',
            "These issues were approved for a scheduled send and their date has passed, but the send never started\n"
            ."because their send state was empty (copied issues). So that nothing old goes out by surprise, they\n"
            ."have not been sent and their approval has been removed.\n\n"
            .implode('', $list)
            ."\nIf an issue should still go out, check its date and approve it again in the newsletter back end.\n",
        );
    }

    private function mail(string $subject, string $text): void
    {
        $this->framework->initialize();

        [, $admin] = StringUtil::splitFriendlyEmail((string) $this->framework->getAdapter(Config::class)->get('adminEmail'));
        $recipient = $this->sendConfig['alert_recipient'] ?: $admin;

        if (!$recipient) {
            $this->logger->critical('No recipient for the newsletter alert: set vhug_newsletter_elements.scheduled_send.alert_recipient');

            return;
        }

        $this->mailer->send((new Email())->from($admin ?: $recipient)->to($recipient)->subject($subject)->text($text));
    }
}
