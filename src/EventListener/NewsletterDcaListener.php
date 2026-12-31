<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\EventListener;

use Contao\Config;
use Contao\CoreBundle\Cron\Cron;
use Contao\CoreBundle\DataContainer\DataContainerOperation;
use Contao\CoreBundle\DataContainer\RecordLabel;
use Contao\CoreBundle\DependencyInjection\Attribute\AsCallback;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DataContainer;
use Contao\Date;
use Contao\Input;
use Contao\Message;
use Contao\StringUtil;
use Contao\System;
use Doctrine\DBAL\Connection;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Contracts\Translation\TranslatorInterface;
use VHUG\NewsletterElementsBundle\Backend\SendStatus;
use VHUG\NewsletterElementsBundle\ScheduledSend\DbalSendStorage;

class NewsletterDcaListener
{
    public function __construct(
        private readonly Connection $connection,
        private readonly ContaoFramework $framework,
        private readonly RequestStack $requestStack,
        private readonly TranslatorInterface $translator,
        #[Autowire(service: 'contao.cron')]
        private readonly Cron $cron,
        private readonly SendStatus $status,
    ) {
    }

    #[AsCallback(table: 'tl_newsletter', target: 'config.onload')]
    public function onLoad(DataContainer|null $dc = null): void
    {
        $this->decorateLabel();

        $request = $this->requestStack->getCurrentRequest();
        $id = (int) ($request?->query->get('id') ?? 0);
        $key = $request?->query->get('key');
        $edit = 'edit' === $request?->query->get('act');

        if (!$id || 'tl_newsletter' !== $request->query->get('table') && !$edit) {
            return;
        }

        if ('send' !== $key && !$edit) {
            return;
        }

        $row = $this->connection->fetchAssociative('SELECT * FROM tl_newsletter WHERE id=?', [$id]);

        if (!$row) {
            return;
        }

        $messages = $this->framework->getAdapter(Message::class);

        // A manual send must not run next to or on top of a scheduled send
        if ('send' === $key) {
            if ($reason = $this->whyNoManualSend($row)) {
                $messages->addError($this->trans($reason));

                throw new RedirectResponseException($this->listUrl($row));
            }

            if (\in_array($row['sendState'], ['idle', 'dryrun', ''], true)) {
                if ($this->startsManualSend($request)) {
                    // It replaces the scheduled send, and it ends a finished test: the
                    // "sent" flag must not be read as the work of the scheduled send
                    // Only if the cron has not been faster, decided by the statement itself
                    $this->connection->executeStatement(
                        "UPDATE tl_newsletter SET sendApproved=0, sendState='idle', sendError='', sendDone=0, sendTotal=0
                            WHERE id=? AND sendState IN ('idle', 'dryrun', '')",
                        [$id],
                    );

                    // Not the affected rows: there may have been nothing to change
                    if ('idle' !== $this->connection->fetchOne('SELECT sendState FROM tl_newsletter WHERE id=?', [$id])) {
                        $messages->addError($this->trans('nlSendBlockedMeanwhile'));

                        throw new RedirectResponseException($this->listUrl($row));
                    }

                    $row['sendApproved'] = 0;
                } elseif ($row['sent']) {
                    $messages->addInfo($this->trans('nlSendMarkedSent'));
                }
            }
        }

        if ($this->countElements($id)) {
            if ('send' === $key) {
                $messages->addInfo($this->trans('nlSendElements'));
            } else {
                // With elements the content field is only the teaser
                $GLOBALS['TL_LANG']['tl_newsletter']['content'] = [$this->trans('nlTeaser'), $this->trans('nlTeaserHelp')];
            }
        }

        if ('send' === $key && $row['sendApproved']) {
            $messages->addInfo($this->status->isTest($row)
                ? \sprintf($this->trans('nlSendScheduledTest'), $this->status->countTestRecipients($row))
                : $this->trans('nlSendScheduled'));
        }

        if (!$edit) {
            return;
        }

        if ($this->hasState($row)) {
            $messages->addInfo(StringUtil::specialchars($this->describeState($row)));

            if ($row['sendError']) {
                $error = DbalSendStorage::STOPPED_BEFORE_TEST === $row['sendError'] ? $this->trans('nlStoppedBeforeTest') : $row['sendError'];
                $messages->addError(StringUtil::specialchars($error));
            }
        }

        if ($row['sendApproved'] && !$this->cron->hasMinutelyCliCron()) {
            $messages->addInfo($this->trans('nlNoCron'));
        }
    }

    #[AsCallback(table: 'tl_newsletter', target: 'list.operations.nlContinue.button')]
    public function continueButton(DataContainerOperation $operation): void
    {
        $row = $operation->getRecord();

        if (!$this->status->canContinue($row)) {
            $operation->hide();

            return;
        }

        if ($this->status->isTest($row)) {
            $operation['label'] = $this->trans('nlContinueTest');
            $operation['title'] = \sprintf($this->trans('nlContinueTestTitle'), $row['id']);
        }

        // The confirm dialog of core, as for "delete". The hash lets the action check that
        // the dialog still told the truth when it was confirmed
        $question = json_encode($this->status->continueQuestion($row), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);

        $operation['href'] .= '&confirm='.$this->status->continueHash($row);
        $operation['attributes']->set('data-action', 'contao--scroll-offset#store');
        $operation['attributes']->set('onclick', 'if(!confirm('.$question.'))return false');
    }

    #[AsCallback(table: 'tl_newsletter', target: 'list.operations.nlCancel.button')]
    public function cancelButton(DataContainerOperation $operation): void
    {
        $row = $operation->getRecord();

        if (empty($row['sendApproved']) || 'sent' === ($row['sendState'] ?? null)) {
            $operation->hide();

            return;
        }

        if ($this->status->isTest($row)) {
            $operation['label'] = $this->trans('nlCancelTest');
            $operation['title'] = \sprintf($this->trans('nlCancelTestTitle'), $row['id']);
        }
    }

    /**
     * Saving a finished test again allows the next scheduled send, and saving without
     * the approval cancels. An issue on which the send to the subscribers has started
     * returns to "failed": the scheduled send would never pick it up in "idle".
     */
    #[AsCallback(table: 'tl_newsletter', target: 'config.onsubmit')]
    public function onSubmit(DataContainer $dc): void
    {
        $row = $this->connection->fetchAssociative('SELECT * FROM tl_newsletter WHERE id=?', [$dc->id]);

        if (!$row) {
            return;
        }

        $started = $this->status->scheduledSendStarted($row);
        $state = $row['sendState'];

        // An approval would promise a send which never happens
        if ($row['sendApproved'] && $row['sent'] && ('idle' === $state || ('dryrun' === $state && !$started))) {
            $this->connection->update('tl_newsletter', ['sendApproved' => 0], ['id' => $row['id']]);
            $this->framework->getAdapter(Message::class)->addInfo($this->trans($started ? 'nlSendBlockedPartly' : 'nlMarkedSent'));
        }

        if ($started && ('dryrun' === $state || ('sending' === $state && !$row['sendApproved']))) {
            $this->connection->update(
                'tl_newsletter',
                ['sendState' => 'failed', 'sendError' => $this->trans('nlCancelledPartly'), 'sendLock' => 0, ...$this->status->freshCounts($row)],
                ['id' => $row['id']],
            );
        } elseif (!$started && ('dryrun' === $state || (!$row['sendApproved'] && ('sending' === $state || ('failed' === $state && $row['sendTestOnly']))))) {
            $this->connection->update('tl_newsletter', ['sendState' => 'idle', 'sendError' => '', 'sendLock' => 0, 'sendDone' => 0, 'sendTotal' => 0], ['id' => $row['id']]);
        } elseif ('failed' === $state) {
            $this->connection->update('tl_newsletter', $this->status->freshCounts($row), ['id' => $row['id']]);
        }
    }

    #[AsCallback(table: 'tl_newsletter', target: 'config.ondelete')]
    public function onDelete(DataContainer $dc): void
    {
        $this->connection->delete('tl_newsletter_send_log', ['pid' => $dc->id]);
    }

    /**
     * Adds the number of elements and the send state to the list label. Core returns
     * an array in Contao 5 and a RecordLabel in Contao 6.
     */
    private function decorateLabel(): void
    {
        $original = $GLOBALS['TL_DCA']['tl_newsletter']['list']['label']['label_callback'] ?? null;

        if (!\is_array($original)) {
            return;
        }

        $GLOBALS['TL_DCA']['tl_newsletter']['list']['label']['label_callback'] = function (array $row, ...$arguments) use ($original) {
            $label = System::importStatic($original[0])->{$original[1]}($row, ...$arguments);
            $count = $this->countElements((int) $row['id']);
            $info = [$count ? \sprintf($this->trans('nlElementCount'), $count) : $this->trans('nlClassic')];

            if ($this->hasState($row)) {
                $info[] = $this->describeState($row);
            }

            $suffix = ' <span class="label-info">['.StringUtil::specialchars(implode(', ', $info)).']</span>';

            if ('failed' === $row['sendState']) {
                $suffix = '<span style="color:var(--red,#c33)">'.$suffix.'</span>';
            }

            if ($label instanceof RecordLabel) {
                $label->htmlLabel = ($label->htmlLabel ?? StringUtil::specialchars($label->label)).$suffix;
            } else {
                $label = (array) $label;
                $label[0] .= $suffix;
            }

            return $label;
        };
    }

    /**
     * The key of the message which says why the send page is closed, and what helps.
     */
    private function whyNoManualSend(array $row): string|null
    {
        $started = $this->status->scheduledSendStarted($row);
        $test = (bool) $row['sendTestOnly'];

        return match ($row['sendState']) {
            'sending' => $test ? 'nlSendBlockedTestRunning' : 'nlSendBlockedRunning',
            'failed' => match (true) {
                !$test => 'nlSendBlocked',
                $started => 'nlSendBlockedTestPartly',
                default => 'nlSendBlockedTest',
            },
            'dryrun' => $started ? 'nlSendBlockedAfterTest' : null,
            // Only the send log can say so here
            'idle' => $started ? 'nlSendBlockedPartly' : null,
            default => null,
        };
    }

    /**
     * The request with which core sends the mails, not its form and not the preview mail.
     */
    private function startsManualSend(Request $request): bool
    {
        $token = $request->query->get('token');

        return $token && !$request->query->has('preview') && $request->hasSession() && $token === $request->getSession()->get('tl_newsletter_send');
    }

    /**
     * Whether there is something to say about the scheduled send. Not for an issue
     * which is marked as sent and idle: it is never picked up.
     */
    private function hasState(array $row): bool
    {
        return 'idle' !== $row['sendState'] || ($row['sendApproved'] && !$row['sent']);
    }

    private function describeState(array $row): string
    {
        $date = static fn (mixed $time): string => $time ? Date::parse(Config::get('datimFormat'), (int) $time) : '-';

        if ($this->status->isTest($row)) {
            // Never the stored numbers: they may come from a send to the subscribers
            $count = $this->status->countTestRecipients($row);

            return match ($row['sendState']) {
                'sending' => \sprintf($this->trans('nlStateTestSending'), $count),
                'failed' => \sprintf($this->trans('nlStateTestFailed'), $count),
                'dryrun' => \sprintf($this->trans('nlStateDryRun'), $count),
                default => \sprintf($this->trans('nlStateTestPlanned'), $date($row['sendAt']), $count),
            };
        }

        return match ($row['sendState']) {
            'sending' => \sprintf($this->trans('nlStateSending'), $row['sendDone'], $row['sendTotal']),
            'failed' => \sprintf($this->trans('nlStateFailed'), $row['sendDone'], $row['sendTotal']),
            'sent' => \sprintf($this->trans('nlStateSent'), $date($row['date'])),
            default => \sprintf($this->trans('nlStatePlanned'), $date($row['sendAt'])),
        };
    }

    /**
     * The visibility rule of ContentModel::findPublishedByPidAndTable(), as used by the renderer.
     */
    private function countElements(int $id): int
    {
        $time = Date::floorToMinute();

        return (int) $this->connection->fetchOne(
            "SELECT COUNT(*) FROM tl_content WHERE pid=? AND ptable='tl_newsletter' AND tstamp!=0
                AND invisible=0 AND (start='' OR start<=?) AND (stop='' OR stop>?)",
            [$id, $time, $time],
        );
    }

    private function listUrl(array $row): string
    {
        $request = $this->requestStack->getCurrentRequest();

        return $request->getSchemeAndHttpHost().$request->getBaseUrl().$request->getPathInfo().'?do=newsletter&table=tl_newsletter&id='.$row['pid'];
    }

    private function trans(string $key): string
    {
        return $this->translator->trans('MSC.'.$key, [], 'contao_default');
    }
}
