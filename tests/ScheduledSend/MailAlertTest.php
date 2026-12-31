<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\ScheduledSend;

use Contao\Config;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\Mailer\Mailer;
use VHUG\NewsletterElementsBundle\ScheduledSend\Issue;
use VHUG\NewsletterElementsBundle\ScheduledSend\MailAlert;
use VHUG\NewsletterElementsBundle\ScheduledSend\MailerBypassedException;
use VHUG\NewsletterElementsBundle\ScheduledSend\SynchronousMailer;

class MailAlertTest extends TestCase
{
    public function testAFailedTestSendNamesTheTestRecipients(): void
    {
        $text = $this->alert(new Issue(3, 'Subject', 1, 'Channel', true, ['one@example.com', 'two@example.com']), 0, 2);

        $this->assertStringContainsString("Test send to: one@example.com, two@example.com\nSent: 0 of 2\n", $text);
    }

    public function testAFailedSendCountsTheRecipients(): void
    {
        $text = $this->alert(new Issue(3, 'Subject', 1, 'Channel', false, ['one@example.com']), 1, 5);

        $this->assertStringContainsString("Sent: 1 of 5\n", $text);
        $this->assertStringNotContainsString('one@example.com', $text);
    }

    public function testWarnsAboutAQueuedMail(): void
    {
        $issue = new Issue(3, 'Subject', 1, 'Channel');

        $this->assertStringContainsString('sends it again', $this->alert($issue, 1, 5, (new MailerBypassedException('a@example.com'))->getMessage()));
        $this->assertStringNotContainsString('sends it again', $this->alert($issue, 1, 5));
    }

    private function alert(Issue $issue, int $done, int $total, string $error = 'Connection refused'): string
    {
        $config = $this->createStub(Adapter::class);
        $config->method('__call')->willReturn('admin@example.com');

        $framework = $this->createStub(ContaoFramework::class);
        $framework->method('getAdapter')->willReturn($config);

        $transport = new RecordingTransport('main');
        $alert = new MailAlert($framework, new SynchronousMailer(new Mailer($transport)), new NullLogger(), ['alert_recipient' => null]);
        $alert->failed($issue, $done, $total, $error);

        return (string) $transport->sent[0]->getTextBody();
    }
}
