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
    /** @var array<int, int> */
    private array $subscribers = [];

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
        return \count($this->testRecipients($row));
    }

    public function scheduledSendStarted(array $row): bool
    {
        return $this->storage->scheduledSendStarted((int) $row['id']);
    }

    /**
     * The number of subscribers in the send log.
     */
    public function countLogged(array $row): int
    {
        return $this->storage->countDone((int) $row['id']);
    }

    /**
     * The number of subscribers who would get the issue now.
     */
    public function countRemaining(array $row): int
    {
        return $this->storage->countRemaining($this->issue($row));
    }

    /**
     * The active subscribers of a channel. Counted once per request, the list shows
     * the number on every planned issue.
     */
    public function countSubscribers(int $channel): int
    {
        return $this->subscribers[$channel] ??= (int) $this->connection->fetchOne('SELECT COUNT(DISTINCT email) FROM tl_newsletter_recipients WHERE pid=? AND active=1', [$channel]);
    }

    /**
     * The numbers to store when a send starts again or stops, so that none of an
     * earlier attempt (or of the other mode) remain. Once the send to the
     * subscribers has started they are always those of the subscribers.
     *
     * @return array{sendDone: int, sendTotal: int}
     */
    public function freshCounts(array $row): array
    {
        if ($row['sendTestOnly'] && !$this->scheduledSendStarted($row)) {
            return ['sendDone' => 0, 'sendTotal' => $this->countTestRecipients($row)];
        }

        $done = $this->storage->countDone((int) $row['id']);

        return ['sendDone' => $done, 'sendTotal' => $done + $this->storage->countRemaining($this->issue($row))];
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
            $question = \sprintf($this->trans('nlConfirmContinue'), $this->storage->countRemaining($this->issue($row)), StringUtil::decodeEntities($channel));
        }

        if (MailerBypassedException::matches((string) $row['sendError'])) {
            $question .= "\n\n".$this->trans('nlConfirmQueued');
        }

        return $question;
    }

    /**
     * Sent along with the click. If it no longer fits, the question which was
     * confirmed is out of date, or the same number now stands for other people.
     */
    public function continueHash(array $row): string
    {
        $addresses = $row['sendTestOnly'] ? $this->testRecipients($row) : $this->storage->remainingAddresses($this->issue($row));
        sort($addresses);

        return substr(hash('sha256', $this->continueQuestion($row)."\n".implode("\n", $addresses)), 0, 16);
    }

    /**
     * @return list<string>
     */
    private function testRecipients(array $row): array
    {
        return DbalSendStorage::parseRecipients((string) $this->connection->fetchOne('SELECT nl_testRecipients FROM tl_newsletter_channel WHERE id=?', [$row['pid']]));
    }

    private function issue(array $row): Issue
    {
        return new Issue((int) $row['id'], '', (int) $row['pid'], '');
    }

    private function trans(string $key): string
    {
        return $this->translator->trans('MSC.'.$key, [], 'contao_default');
    }
}
