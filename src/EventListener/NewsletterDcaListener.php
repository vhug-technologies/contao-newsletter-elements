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
use VHUG\NewsletterElementsBundle\ScheduledSend\MailerBypassedException;

class NewsletterDcaListener
{
    /** What the send page showed, to refuse a click on an outdated one */
    private const PAGE = 'nl_send_page';

    /** Messages of "save and close", for which Contao drops all messages */
    private const SAVED = 'nl_saved_messages';

    /** @var array<int, bool> Issues whose "test send only" is being unticked: were they approved? */
    private array $endedTests = [];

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

        if ($request?->isMethod('GET') && $request->hasSession()) {
            foreach ($request->getSession()->remove(self::SAVED) ?? [] as $message) {
                $this->framework->getAdapter(Message::class)->addInfo($message);
            }
        }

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

            if ($this->startsManualSend($request)) {
                if (!$this->takeManualSend($request, $row)) {
                    $messages->addError($this->trans('nlSendBlockedMeanwhile'));

                    throw new RedirectResponseException($this->listUrl($row));
                }

                $row = [...$row, ...$this->connection->fetchAssociative('SELECT sendState, sendApproved FROM tl_newsletter WHERE id=?', [$id])];
            } else {
                if ($request->hasSession()) {
                    $request->getSession()->set(self::PAGE, ['id' => $id, 'state' => $row['sendState'], 'sent' => (int) $row['sent']]);
                }

                $logged = 'sent' === $row['sendState'] ? 0 : $this->status->countLogged($row);

                if ($logged) {
                    $messages->addInfo(\sprintf($this->trans('nlSendPartlyOld'), $logged));
                } elseif ($row['sent'] || 'sent' === $row['sendState']) {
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

        if ('send' === $key && $row['sendApproved'] && !$row['sent']) {
            $messages->addInfo($this->status->isTest($row)
                ? \sprintf($this->trans('nlSendScheduledTest'), $this->status->countTestRecipients($row))
                : $this->trans('nlSendScheduled'));
        }

        // Not while saving: the message would show up next to the one about the new state
        if (!$edit || $request->isMethod('POST')) {
            return;
        }

        if ($this->hasState($row)) {
            $messages->addInfo(StringUtil::specialchars($this->describeState($row)));

            if ($row['sendError']) {
                $messages->addError(StringUtil::specialchars($this->describeError($row['sendError'])));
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

        if ('failed' !== ($row['sendState'] ?? null)) {
            $operation->hide();

            return;
        }

        if ($this->status->isTest($row)) {
            $operation['label'] = $this->trans('nlContinueTest');
            $operation['title'] = \sprintf($this->trans('nlContinueTestTitle'), $row['id']);
        }

        if ($row['sendTestOnly'] && !$this->status->countTestRecipients($row)) {
            $operation['attributes']->set('onclick', 'alert('.$this->js($this->trans('nlNoTestRecipients')).');return false');

            return;
        }

        // The confirm dialog of core, as for "delete". The hash lets the action check that
        // the dialog still told the truth when it was confirmed
        $question = $this->js($this->status->continueQuestion($row));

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
     * Runs before the new value is stored.
     */
    #[AsCallback(table: 'tl_newsletter', target: 'fields.sendTestOnly.save')]
    public function onSaveTestOnly(mixed $value, DataContainer $dc): mixed
    {
        $approved = $value ? false : $this->connection->fetchOne('SELECT sendApproved FROM tl_newsletter WHERE id=? AND sendTestOnly=1', [$dc->id]);

        if (false !== $approved) {
            $this->endedTests[(int) $dc->id] = (bool) $approved;
        }

        return $value;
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
        $wasApproved = $this->endedTests[(int) $row['id']] ?? null;

        // A test which reached no subscriber is over with the box, whether it was done
        // or had failed: the issue is planned like any other
        if (null !== $wasApproved && !$started && 'sent' !== $state) {
            $this->connection->update('tl_newsletter', ['sendState' => 'idle', 'sendError' => '', 'sendLock' => 0, 'sendDone' => 0, 'sendTotal' => 0], ['id' => $row['id']]);
            $state = 'idle';

            // An approved test becomes a send to the subscribers. Never without a word
            if ($wasApproved && $row['sendApproved'] && !$row['sent']) {
                $subscribers = $this->status->countRemaining($row);

                if ($row['sendAt'] && (int) $row['sendAt'] <= time()) {
                    $this->connection->update('tl_newsletter', ['sendApproved' => 0], ['id' => $row['id']]);
                    $this->note(\sprintf($this->trans('nlTestOverNotApproved'), $subscribers));

                    return;
                }

                if ($row['sendAt']) {
                    $this->note(\sprintf($this->trans('nlNowForSubscribers'), $subscribers, $this->date($row['sendAt'])));
                }
            }
        }

        if ($row['sendApproved'] && !$row['sendAt'] && !$row['sent'] && \in_array($state, ['idle', 'dryrun'], true)) {
            $this->note($this->trans('nlNoDate'));
        }

        // An approval would promise a send which never happens
        if ($row['sendApproved'] && $row['sent'] && ('idle' === $state || ('dryrun' === $state && !$started))) {
            $this->connection->update('tl_newsletter', ['sendApproved' => 0], ['id' => $row['id']]);
            $this->note($this->trans('nlMarkedSent'));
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

            // On the span itself, "label-info" has its own colour
            $style = 'failed' === $row['sendState'] ? ' style="color:var(--red,#c33)"' : '';
            $suffix = ' <span class="label-info"'.$style.'>['.StringUtil::specialchars(implode(', ', $info)).']</span>';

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
     * Whether nothing has happened to the issue since its send page was shown. The first
     * request of a send compares and, in the same statement, ends the scheduled send.
     * The following ones carry the same token and only must find the issue as left.
     */
    private function takeManualSend(Request $request, array $row): bool
    {
        $session = $request->getSession();
        $page = $session->get(self::PAGE);
        $token = $request->query->get('token');

        if (($page['id'] ?? null) !== (int) $row['id']) {
            return false;
        }

        if (($page['token'] ?? null) !== $token) {
            $after = 'sent' === $page['state'] ? 'sent' : 'idle';

            // It replaces the scheduled send, and it ends a finished test: the "sent"
            // flag must not be read as the work of the scheduled send. "sendState" is set
            // last, the other columns read the old one
            $this->connection->executeStatement(
                "UPDATE tl_newsletter SET sendApproved=IF(sendState='sent', sendApproved, 0), sendError=IF(sendState='sent', sendError, ''),
                    sendDone=IF(sendState='sent', sendDone, 0), sendTotal=IF(sendState='sent', sendTotal, 0), sendState=?
                    WHERE id=? AND sendState=? AND sent=?",
                [$after, $row['id'], $page['state'], $page['sent']],
            );

            $page = ['id' => (int) $row['id'], 'state' => $after, 'sent' => $page['sent'], 'token' => $token];

            // Not the affected rows: there may have been nothing to change
            if (!$this->connection->fetchOne('SELECT 1 FROM tl_newsletter WHERE id=? AND sendState=? AND sent=?', [$row['id'], $after, $page['sent']])) {
                return false;
            }

            $session->set(self::PAGE, $page);

            return true;
        }

        // Core has set "sent" by now, unless the send started with an offset
        return $page['state'] === $this->connection->fetchOne('SELECT sendState FROM tl_newsletter WHERE id=?', [$row['id']]);
    }

    /**
     * The stored errors are English, as in the alert mail and the log. Errors of the
     * mail server or of PHP stay as they are.
     */
    private function describeError(string $error): string
    {
        if (preg_match('/^(\d+) (test )?mail\(s\) (?:rejected by the transport|could not be sent), see the system log$/', $error, $match)) {
            return \sprintf($this->trans($match[2] ?? '' ? 'nlErrorTestMails' : 'nlErrorMails'), $match[1]);
        }

        return match (true) {
            DbalSendStorage::STOPPED_BEFORE_TEST === $error => $this->trans('nlStoppedBeforeTest'),
            'The channel has no test recipients' === $error => $this->trans('nlNoTestRecipients'),
            'The channel has no active recipients' === $error => $this->trans('nlErrorNoRecipients'),
            MailerBypassedException::matches($error) => $this->trans('nlErrorQueued').' ('.$error.')',
            default => $error,
        };
    }

    /**
     * A message about what saving did. After "save and close" Contao resets the
     * messages, so it is kept for the list which follows.
     */
    private function note(string $message): void
    {
        $this->framework->getAdapter(Message::class)->addInfo($message);
        $request = $this->requestStack->getCurrentRequest();

        if ($request?->request->has('saveNclose') && $request->hasSession()) {
            $session = $request->getSession();
            $session->set(self::SAVED, [...$session->get(self::SAVED, []), $message]);
        }
    }

    private function date(mixed $time): string
    {
        return $time ? Date::parse(Config::get('datimFormat'), (int) $time) : '-';
    }

    private function js(string $text): string
    {
        return json_encode($text, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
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
        // A send to the subscribers which stopped stays one, even with "test send only" ticked since
        if ($this->status->isTest($row) && !('failed' === $row['sendState'] && $this->status->scheduledSendStarted($row))) {
            // Never the stored numbers: they may come from a send to the subscribers
            $count = $this->status->countTestRecipients($row);

            return match ($row['sendState']) {
                'sending' => \sprintf($this->trans('nlStateTestSending'), $count),
                'failed' => \sprintf($this->trans('nlStateTestFailed'), $count),
                'dryrun' => \sprintf($this->trans('nlStateDryRun'), $count),
                default => \sprintf($this->trans('nlStateTestPlanned'), $this->date($row['sendAt']), $count),
            };
        }

        return match ($row['sendState']) {
            'sending' => \sprintf($this->trans('nlStateSending'), $row['sendDone'], $row['sendTotal']),
            'failed' => \sprintf($this->trans('nlStateFailed'), $row['sendDone'], $row['sendTotal']),
            'sent' => \sprintf($this->trans('nlStateSent'), $this->date($row['date'])),
            default => \sprintf($this->trans('nlStatePlanned'), $this->date($row['sendAt']), $this->status->countSubscribers((int) $row['pid'])),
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
