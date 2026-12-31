<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\ScheduledSend;

interface AlertInterface
{
    public function failed(Issue $issue, int $done, int $total, string $error): void;

    /**
     * Approved and overdue issues which are not sent: their approval has been removed.
     *
     * @param list<Issue> $issues
     */
    public function approvalRemoved(array $issues): void;
}
