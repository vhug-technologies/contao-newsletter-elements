<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Backend;

use Contao\StringUtil;
use Doctrine\DBAL\Connection;
use Symfony\Contracts\Translation\TranslatorInterface;
use VHUG\NewsletterElementsBundle\ScheduledSend\DbalSendStorage;
use VHUG\NewsletterElementsBundle\ScheduledSend\Issue;
use VHUG\NewsletterElementsBundle\ScheduledSend\MailerBypassedException;
use VHUG\NewsletterElementsBundle\ScheduledSend\SendStorageInterface;

/**
 * What the back end says about the scheduled send of an issue, read from the
 * database as it is now. "$row" is a row of tl_newsletter.
 */
class SendStatus
{
    public function __construct(
        private readonly Connection $connection,
        private readonly SendStorageInterface $storage,
        private readonly TranslatorInterface $translator,
    ) {
    }

    /**
     * A sent issue was a real send, even if "test send only" has been ticked since.
     */
    public function isTest(array $row): bool
    {
        return 'dryrun' === $row['sendState'] || ('sent' !== $row['sendState'] && $row['sendTestOnly']);
    }

    public function countTestRecipients(array $row): int
    {
        $list = (string) $this->connection->fetchOne('SELECT nl_testRecipients FROM tl_newsletter_channel WHERE id=?', [$row['pid']]);

        return \count(DbalSendStorage::parseRecipients($list));
    }

    /**
     * The numbers to store when a send starts again, so that none of an earlier
     * attempt (or of the other mode) remain.
     *
     * @return array{sendDone: int, sendTotal: int}
     */
    public function freshCounts(array $row): array
    {
        if ($row['sendTestOnly']) {
            return ['sendDone' => 0, 'sendTotal' => $this->countTestRecipients($row)];
        }

        $done = $this->storage->countDone((int) $row['id']);

        return ['sendDone' => $done, 'sendTotal' => $done + $this->countOpenRecipients($row)];
    }

    /**
     * The question before "Continue send": who gets the mail.
     */
    public function continueQuestion(array $row): string
    {
        if ($row['sendTestOnly']) {
            $question = \sprintf($this->trans('nlConfirmContinueTest'), $this->countTestRecipients($row));
        } else {
            $channel = (string) $this->connection->fetchOne('SELECT title FROM tl_newsletter_channel WHERE id=?', [$row['pid']]);
            $question = \sprintf($this->trans('nlConfirmContinue'), $this->countOpenRecipients($row), StringUtil::decodeEntities($channel));
        }

        if (MailerBypassedException::matches((string) $row['sendError'])) {
            $question .= "\n\n".$this->trans('nlConfirmQueued');
        }

        return $question;
    }

    /**
     * Sent along with the click. If it no longer fits, the question which was
     * confirmed is out of date.
     */
    public function continueHash(array $row): string
    {
        return substr(hash('sha256', $this->continueQuestion($row)), 0, 16);
    }

    private function countOpenRecipients(array $row): int
    {
        return $this->storage->countRemaining(new Issue((int) $row['id'], '', (int) $row['pid'], ''));
    }

    private function trans(string $key): string
    {
        return $this->translator->trans('MSC.'.$key, [], 'contao_default');
    }
}
