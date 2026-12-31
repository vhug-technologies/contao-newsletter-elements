<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\Backend;

use Contao\CoreBundle\Cron\Cron;
use Contao\CoreBundle\Exception\RedirectResponseException;
use Contao\CoreBundle\Framework\Adapter;
use Contao\CoreBundle\Framework\ContaoFramework;
use Contao\DataContainer;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Clock\NativeClock;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use VHUG\NewsletterElementsBundle\Backend\NewsletterActions;
use VHUG\NewsletterElementsBundle\Backend\SendStatus;
use VHUG\NewsletterElementsBundle\EventListener\NewsletterDcaListener;
use VHUG\NewsletterElementsBundle\Rendering\MailImageFactory;
use VHUG\NewsletterElementsBundle\Rendering\MailLinter;
use VHUG\NewsletterElementsBundle\Rendering\NewsletterRenderer;
use VHUG\NewsletterElementsBundle\ScheduledSend\AlertInterface;
use VHUG\NewsletterElementsBundle\ScheduledSend\DbalSendStorage;
use VHUG\NewsletterElementsBundle\ScheduledSend\DispatcherInterface;
use VHUG\NewsletterElementsBundle\ScheduledSend\Issue;
use VHUG\NewsletterElementsBundle\ScheduledSend\ScheduledSendRunner;

/**
 * The buttons of the back end on a real database: what they may do to an issue
 * depends on whether subscribers already got it. Needs an empty database like
 * DbalSendStorageTest.
 */
class SendStateTest extends TestCase
{
    private Connection $db;

    private SendStatus $status;

    private RequestStack $requestStack;

    private Session|null $session = null;

    /** @var list<string> */
    private array $mails = [];

    /** @var list<string> */
    private array $messages = [];

    protected function setUp(): void
    {
        $GLOBALS['TL_CONFIG']['datimFormat'] = 'Y-m-d H:i';

        if (!$url = getenv('TEST_DATABASE_URL')) {
            $this->markTestSkipped('Set TEST_DATABASE_URL to an empty database');
        }

        $this->db = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url));

        foreach (['tl_newsletter', 'tl_newsletter_channel', 'tl_newsletter_recipients', 'tl_newsletter_send_log', 'tl_content', 'tl_member'] as $table) {
            $this->db->executeStatement("DROP TABLE IF EXISTS $table");
        }

        $this->db->executeStatement("CREATE TABLE tl_newsletter (id INT PRIMARY KEY, pid INT DEFAULT 1, subject VARCHAR(255) DEFAULT '', date VARCHAR(10) DEFAULT '', sendAt VARCHAR(10) DEFAULT '1', sent INT DEFAULT 0, sendApproved INT DEFAULT 1, sendTestOnly INT DEFAULT 0, sendState VARCHAR(16) DEFAULT 'idle', sendLock INT DEFAULT 0, sendDone INT DEFAULT 0, sendTotal INT DEFAULT 0, sendError VARCHAR(255) DEFAULT '')");
        $this->db->executeStatement('CREATE TABLE tl_newsletter_channel (id INT PRIMARY KEY, title VARCHAR(255), nl_testRecipients VARCHAR(255))');
        $this->db->executeStatement('CREATE TABLE tl_newsletter_recipients (id INT AUTO_INCREMENT PRIMARY KEY, pid INT, email VARCHAR(255), active INT DEFAULT 1)');
        $this->db->executeStatement('CREATE TABLE tl_newsletter_send_log (pid INT, recipient VARCHAR(255), tstamp INT, UNIQUE (pid, recipient))');
        $this->db->executeStatement("CREATE TABLE tl_content (pid INT, ptable VARCHAR(64), tstamp INT, invisible INT, start VARCHAR(10), stop VARCHAR(10))");
        $this->db->executeStatement('CREATE TABLE tl_member (email VARCHAR(255), disable INT, start VARCHAR(10), stop VARCHAR(10))');
        $this->db->insert('tl_newsletter_channel', ['id' => 1, 'title' => 'Channel', 'nl_testRecipients' => 'one@example.com, two@example.com']);

        foreach (range(1, 7) as $number) {
            $this->db->insert('tl_newsletter_recipients', ['pid' => 1, 'email' => "reader$number@example.com"]);
        }

        $this->status = new SendStatus($this->db, new DbalSendStorage($this->db), $this->translator());
        $this->requestStack = new RequestStack();
    }

    public function testCancellingAContinuedTestKeepsAPartlySentIssueFailed(): void
    {
        $this->partlySent(['sendTestOnly' => 1]);

        $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);
        $this->assertState('sending', 3, 7);

        $this->press('cancelSend');

        $this->assertState('failed', 3, 7);
    }

    public function testSavingAfterATestReturnsAPartlySentIssueToFailed(): void
    {
        $this->partlySent(['sendTestOnly' => 1, 'sendState' => 'dryrun', 'sendError' => DbalSendStorage::STOPPED_BEFORE_TEST, 'sendDone' => 0, 'sendTotal' => 2]);

        $this->save();

        $this->assertState('failed', 3, 7);
    }

    public function testNoManualSendAfterTheTestOfAPartlySentIssue(): void
    {
        $this->partlySent(['sendTestOnly' => 1, 'sendState' => 'dryrun', 'sendError' => DbalSendStorage::STOPPED_BEFORE_TEST]);

        $this->expectException(RedirectResponseException::class);

        $this->openSendPage();
    }

    public function testCancellingDuringTheFirstMailKeepsTheIssueFailed(): void
    {
        $this->issue(['sent' => 1, 'sendState' => 'sending', 'sendDone' => 0, 'sendTotal' => 7]);
        $this->log(1);

        $this->press('cancelSend');

        $this->assertState('failed', 1, 7);
    }

    public function testOtherAddressesOfTheSameNumberNeedANewConfirmation(): void
    {
        $this->partlySent(['sendTestOnly' => 1]);
        $confirm = $this->status->continueHash($this->row());
        $this->db->update('tl_newsletter_channel', ['nl_testRecipients' => 'customer1@example.com, customer2@example.com'], ['id' => 1]);

        $this->press('continueSend', ['confirm' => $confirm]);

        $this->assertSame('failed', $this->row()['sendState']);

        $this->db->update('tl_newsletter', ['sendTestOnly' => 0], ['id' => 1]);
        $confirm = $this->status->continueHash($this->row());
        $this->db->update('tl_newsletter_recipients', ['email' => 'other@example.com'], ['email' => 'reader7@example.com']);

        $this->press('continueSend', ['confirm' => $confirm]);

        $this->assertSame('failed', $this->row()['sendState']);
    }

    public function testAPureTestGoesBackToIdle(): void
    {
        $this->issue(['sendTestOnly' => 1, 'sendState' => 'failed', 'sendTotal' => 2]);

        $this->press('cancelSend');

        $this->assertState('idle', 0, 0);

        $this->db->update('tl_newsletter', ['sendState' => 'dryrun', 'sendApproved' => 1], ['id' => 1]);
        $this->openSendPage();
        $this->save();

        $this->assertState('idle', 0, 0);
    }

    public function testAnOutdatedSendLinkChangesNothing(): void
    {
        $this->issue(['sendTestOnly' => 1, 'sendState' => 'dryrun']);

        $this->openSendPage(['token' => 'outdated'], 'current');

        $this->assertSame('dryrun', $this->row()['sendState']);
    }

    /**
     * Tested, then sent by hand under 0.9.8: nothing but the "sent" flag tells it.
     */
    public function testAnIssueSentByHandAfterATestIsNeverContinued(): void
    {
        $this->issue(['sent' => 1, 'sendState' => 'dryrun', 'sendTestOnly' => 1]);

        try {
            $this->openSendPage();
        } catch (RedirectResponseException) {
            // Closed or not, what counts is who gets a mail
        }

        $this->save(['sendTestOnly' => 0]);
        $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);
        $this->cron();

        $this->assertSame(['idle', 0], [$this->row()['sendState'], (int) $this->row()['sendApproved']]);
        $this->assertSame([], $this->mails);
    }

    public function testASendStoppedByTheMailServerCanStillBeContinued(): void
    {
        $this->issue(['sent' => 1, 'sendState' => 'failed', 'sendTotal' => 7]);

        $this->press('cancelSend');
        $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);
        $this->cron();

        $this->assertCount(7, $this->mails);
    }

    public function testATestInBetweenDoesNotLoseAStoppedSend(): void
    {
        $this->issue(['sent' => 1, 'sendState' => 'failed', 'sendTestOnly' => 1]);

        $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);
        $this->cron();
        $this->assertSame('dryrun', $this->row()['sendState']);

        $this->save(['sendTestOnly' => 0]);
        $this->assertSame('failed', $this->row()['sendState']);

        $this->mails = [];
        $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);
        $this->cron();

        $this->assertCount(7, $this->mails);
    }

    /**
     * Each message about the closed send page names a way which exists.
     */
    public function testSaysWhatHelpsOnTheClosedSendPage(): void
    {
        $cases = [
            'nlSendBlocked' => [['sendState' => 'failed', 'sent' => 1, 'sendApproved' => 0], 0],
            'nlSendBlockedRunning' => [['sendState' => 'sending'], 0],
            'nlSendBlockedTest' => [['sendState' => 'failed', 'sendTestOnly' => 1], 0],
            'nlSendBlockedTestRunning' => [['sendState' => 'sending', 'sendTestOnly' => 1], 0],
            'nlSendBlockedTestPartly' => [['sendState' => 'failed', 'sent' => 1, 'sendTestOnly' => 1], 3],
            'nlSendBlockedAfterTest' => [['sendState' => 'dryrun', 'sent' => 1, 'sendTestOnly' => 1, 'sendError' => DbalSendStorage::STOPPED_BEFORE_TEST], 3],
        ];

        foreach ($cases as $key => [$data, $logged]) {
            $this->reset($data, $logged);
            $this->messages = [];

            try {
                $this->openSendPage();
                $this->fail("The send page must be closed: $key");
            } catch (RedirectResponseException) {
            }

            $this->assertSame(["MSC.$key"], $this->messages);
        }
    }

    /**
     * One sentence for every combination: nobody who may already have the issue gets
     * it again, and an issue which nobody has can still be sent.
     */
    #[DataProvider('states')]
    public function testNobodyGetsTheIssueTwiceAndAFreshOneStillGoesOut(string $state): void
    {
        $steps = [
            'cron' => fn () => $this->cron(),
            'continue' => fn () => $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]),
            'cancel' => fn () => $this->press('cancelSend'),
            'save' => fn () => $this->save(),
            'approve' => fn () => $this->save(['sendApproved' => 1]),
            'unapprove' => fn () => $this->save(['sendApproved' => 0]),
            'tick test' => fn () => $this->save(['sendTestOnly' => 1]),
            'untick test' => fn () => $this->save(['sendTestOnly' => 0]),
        ];
        $subscribers = array_map(static fn (int $number): string => "reader$number@example.com", range(1, 7));

        // Without a commit after every statement this is many times faster
        $this->db->beginTransaction();

        foreach ([0, 1] as $sent) {
            foreach ([0, 3] as $logged) {
                foreach ([0, 1] as $test) {
                    foreach ([0, 1] as $approved) {
                        $case = "state $state, sent $sent, log $logged, test $test, approved $approved";

                        // "sent" without a log may come from a send by hand. Only a send which is
                        // running or has failed shows that it was the scheduled one
                        $mayHaveIt = match (true) {
                            'sent' === $state => $subscribers,
                            // By hand, also with an offset and next to a log
                            $sent && \in_array($state, ['idle', 'dryrun'], true) => $subscribers,
                            $logged > 0 => \array_slice($subscribers, 0, $logged),
                            default => [],
                        };

                        $this->reset(['sendState' => $state, 'sent' => $sent, 'sendTestOnly' => $test, 'sendApproved' => $approved, 'sendTotal' => 5], $logged);

                        // Every state which the buttons lead to, one example of each way there.
                        // Each is kept as it is in the database, so no way is walked twice
                        $seen = [];
                        $queue = [[[], $this->snapshot(), []]];
                        $complete = false;

                        while (null !== $node = array_shift($queue)) {
                            [$path, $snapshot, $mails] = $node;
                            $changed = true;

                            foreach ($steps as $name => $step) {
                                if ($changed) {
                                    $this->restore($snapshot);
                                }

                                $this->mails = $mails;
                                $step();

                                $readers = array_values(array_intersect($this->mails, $subscribers));
                                $trail = $case.': '.implode(', ', [...$path, $name]);
                                $this->assertSame([], array_values(array_intersect($readers, $mayHaveIt)), $trail);
                                $this->assertSame(array_unique($readers), $readers, $trail);
                                $complete = $complete || 7 === \count($readers);

                                $after = $this->snapshot();
                                $changed = $after !== $snapshot;
                                [$row, $log] = $after;
                                $key = implode('|', [$row['sendState'], $row['sent'], $row['sendApproved'], $row['sendTestOnly'], $row['sendError'], [] !== $this->mails, \count($log)]);

                                if (!isset($seen[$key]) && \count($path) < 4) {
                                    $seen[$key] = true;
                                    $queue[] = [[...$path, $name], $after, $this->mails];
                                }
                            }
                        }

                        if (!$sent && !$logged && 'sent' !== $state) {
                            $this->assertTrue($complete, "Never goes out: $case");
                        }
                    }
                }
            }
        }

        $this->db->rollBack();
    }

    public static function states(): iterable
    {
        foreach (['idle', 'sending', 'failed', 'sent', 'dryrun'] as $state) {
            yield $state => [$state];
        }
    }

    public function testIssuesCopiedWithAnEmptyStateAreRepairedOnce(): void
    {
        $this->issue(['sendState' => '']);
        $this->db->insert('tl_newsletter', ['id' => 2, 'sendState' => '', 'sendAt' => (string) (time() + 3600)]);
        $this->db->insert('tl_newsletter', ['id' => 3, 'sendState' => '', 'sendApproved' => 0]);

        $alerts = [];
        $alert = $this->createStub(AlertInterface::class);
        $alert->method('approvalRemoved')->willReturnCallback(static function (array $issues) use (&$alerts): void {
            $alerts[] = array_column($issues, 'id');
        });

        $this->cron($alert);
        $this->cron($alert);

        $this->assertSame([[1]], $alerts, 'One alert, and only for the overdue approval');
        $this->assertSame([], $this->mails);
        $this->assertSame(
            [['idle', 0], ['idle', 1], ['idle', 0]],
            array_map(static fn (array $row): array => [$row['sendState'], (int) $row['sendApproved']], $this->db->fetchAllAssociative('SELECT * FROM tl_newsletter ORDER BY id')),
        );

        $this->db->update('tl_newsletter', ['sendAt' => '1'], ['id' => 2]);
        $this->cron($alert);

        $this->assertCount(7, $this->mails, 'A future date stays approved and goes out');
    }

    public function testAManualSendDoesNotStartWhenTheCronWasFaster(): void
    {
        $this->issue([]);

        // The cron takes the issue after the click has read it
        $storage = new class($this->db) extends DbalSendStorage {
            public bool $cronIsNext = false;

            public function __construct(private readonly Connection $db)
            {
                parent::__construct($db);
            }

            public function scheduledSendStarted(int $id): bool
            {
                $result = parent::scheduledSendStarted($id);

                if ($this->cronIsNext) {
                    $this->acquireLock($id, time());
                }

                return $result;
            }
        };
        $this->status = new SendStatus($this->db, $storage, $this->translator());
        $this->openSendPage();
        $storage->cronIsNext = true;

        $this->assertClickRefused();
        $this->assertSame(['sending', 1], [$this->row()['sendState'], (int) $this->row()['sendApproved']]);
    }

    /**
     * The page was opened before the scheduled send, the button is clicked afterwards.
     */
    public function testAnOutdatedSendPageDoesNotSendAgain(): void
    {
        $this->issue([]);
        $this->openSendPage();
        $this->cron();

        $this->assertClickRefused();
        $this->assertSame('sent', $this->row()['sendState']);

        // Shown again, it warns and may send, as core does for every sent issue
        $this->messages = [];
        $this->openSendPage();
        $this->assertContains('MSC.nlSendMarkedSent', $this->messages);
        $this->assertNotContains('MSC.nlSendScheduled', $this->messages, 'Nothing is left to replace');
        $this->openSendPage(['token' => 'current'], 'current');
    }

    public function testTheFollowingRequestsOfAManualSendPass(): void
    {
        foreach ([[], ['sent' => 1, 'sendState' => 'sent'], ['sent' => 1, 'sendState' => 'dryrun']] as $data) {
            $this->reset($data, 0);
            $this->sendByHand();
            $this->openSendPage(['token' => 'current', 'start' => 10], 'current');
            $this->openSendPage(['token' => 'current', 'start' => 20], 'current');
        }

        $this->assertNotContains('MSC.nlSendBlockedMeanwhile', $this->messages);
    }

    /**
     * 0.9.8 let such an issue be sent by hand, which with "Offset" leaves no trace.
     */
    public function testAnOldPartlySentIssueIsNeverContinued(): void
    {
        foreach (['idle', 'dryrun'] as $state) {
            $this->reset(['sent' => 1, 'date' => '1', 'sendState' => $state], 3);

            $this->messages = [];
            $this->openSendPage();
            $this->assertContains('MSC.nlSendPartlyOld', $this->messages, 'The page is open, with the warning');

            $this->save();
            $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);
            $this->cron();

            $this->assertSame([], $this->mails, $state);
            $this->assertSame('idle', $this->row()['sendState'], $state);
        }
    }

    public function testUntickingTheTestAfterTheDateRemovesTheApproval(): void
    {
        foreach (['dryrun', 'idle', 'sending', 'failed'] as $state) {
            $this->reset(['sendTestOnly' => 1, 'sendState' => $state], 0);
            $this->messages = [];

            $this->untickTest();

            $this->assertSame(['idle', 0], [$this->row()['sendState'], (int) $this->row()['sendApproved']], $state);
            $this->assertSame(['MSC.nlTestOverNotApproved'], $this->messages, $state);
            $this->cron();
            $this->assertSame([], $this->mails, $state);
        }
    }

    public function testUntickingTheTestBeforeTheDateKeepsTheApproval(): void
    {
        $this->issue(['sendTestOnly' => 1, 'sendState' => 'dryrun', 'sendAt' => (string) (time() + 3600)]);

        $this->untickTest();

        $this->assertSame(['idle', 1], [$this->row()['sendState'], (int) $this->row()['sendApproved']]);
        $this->assertSame(['MSC.nlNowForSubscribers'], $this->messages);
    }

    public function testSaysThatNothingIsSentWithoutADate(): void
    {
        $this->issue(['sendAt' => '']);

        $this->save();

        $this->assertSame(['MSC.nlNoDate'], $this->messages);
    }

    public function testContinueStartsAtOnceAlsoWithAFutureDate(): void
    {
        $this->issue(['sent' => 1, 'sendState' => 'failed', 'sendAt' => (string) (time() + 3600)]);

        $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);
        $this->cron();

        $this->assertCount(7, $this->mails);
    }

    public function testDoesNotContinueATestWithoutTestRecipients(): void
    {
        $this->db->update('tl_newsletter_channel', ['nl_testRecipients' => ''], ['id' => 1]);
        $this->issue(['sendState' => 'failed', 'sendTestOnly' => 1]);

        $this->press('continueSend', ['confirm' => $this->status->continueHash($this->row())]);

        $this->assertSame('failed', $this->row()['sendState']);
        $this->assertSame(['MSC.nlNoTestRecipients'], $this->messages);
    }

    public function testShowsNoStateWhileSaving(): void
    {
        $this->issue(['sendState' => 'failed']);

        $this->openForm('POST');
        $this->assertSame([], $this->messages);

        $this->openForm('GET');
        $this->assertNotSame([], $this->messages);
    }

    public function testShowsKnownErrorsTranslated(): void
    {
        foreach (['2 mail(s) could not be sent, see the system log' => 'nlErrorMails', '1 test mail(s) rejected by the transport, see the system log' => 'nlErrorTestMails', 'The channel has no active recipients' => 'nlErrorNoRecipients'] as $error => $key) {
            $this->reset(['sendState' => 'failed', 'sendError' => $error], 0);
            $this->messages = [];

            $this->openForm('GET');

            $this->assertContains("MSC.$key", $this->messages);
            $this->assertNotContains($error, $this->messages);
        }
    }

    /**
     * As it is on the live site: through opening the form and the send page, saving
     * and the cron before its date.
     */
    public function testTheScheduledIssueStaysUnchanged(): void
    {
        $this->issue(['sendAt' => (string) (time() + 86400 * 28), 'sendTotal' => 5]);
        $row = $this->row();

        $this->openForm('GET');
        $this->openSendPage();
        $this->listener()->onSaveTestOnly('', $this->dc());
        $this->openForm('POST');
        $this->save();
        $this->cron();

        $this->assertSame($row, $this->row());
        $this->assertSame([], $this->mails);
    }

    public function testAFailedTestIsPlannedAgainWithTheDate(): void
    {
        $later = (string) (time() + 3600);

        foreach (['the date is in the future' => [$later, []], 'a new date in the same save' => ['1', ['sendAt' => $later]]] as $case => [$date, $fields]) {
            $this->reset(['sendState' => 'failed', 'sendTestOnly' => 1, 'sendTotal' => 2, 'sendError' => 'x', 'sendAt' => $date], 0);
            $this->messages = [];

            $this->untickTest($fields);

            $this->assertState('idle', 0, 0);
            $this->assertSame([1, ''], [(int) $this->row()['sendApproved'], $this->row()['sendError']], $case);
            $this->assertSame(['MSC.nlNowForSubscribers'], $this->messages, $case);
            $this->db->update('tl_newsletter', ['sendAt' => '1'], ['id' => 1]);
            $this->mails = [];
            $this->cron();
            $this->assertCount(7, $this->mails, $case);
        }
    }

    public function testUntickingTestAndApprovalTogetherEndsAFailedTest(): void
    {
        foreach (['failed', 'dryrun', 'sending'] as $state) {
            $this->reset(['sendState' => $state, 'sendTestOnly' => 1], 0);

            $this->untickTest(['sendApproved' => 0]);

            $this->assertState('idle', 0, 0);
        }
    }

    public function testUntickingTheTestNeverPlansAStoppedSendAgain(): void
    {
        foreach ([[1, 0], [0, 3], [1, 3]] as [$sent, $logged]) {
            foreach ([[], ['sendApproved' => 0]] as $fields) {
                $this->reset(['sendState' => 'failed', 'sendTestOnly' => 1, 'sent' => $sent], $logged);

                $this->untickTest($fields);

                $this->assertSame('failed', $this->row()['sendState']);
            }
        }
    }

    public function testADateOfZeroIsNoDate(): void
    {
        $this->issue(['sendAt' => '0']);

        $this->cron();
        $this->save();

        $this->assertSame([], $this->mails);
        $this->assertSame(['idle', 1], [$this->row()['sendState'], (int) $this->row()['sendApproved']]);
        $this->assertSame(['MSC.nlNoDate'], $this->messages);
    }

    public function testKeepsTheMessageForTheListAfterSaveAndClose(): void
    {
        $this->issue(['sendAt' => '']);
        $this->session = new Session(new MockArraySessionStorage());

        $request = new Request(request: ['saveNclose' => ''], server: ['REQUEST_METHOD' => 'POST']);
        $request->setSession($this->session);
        $this->requestStack->push($request);
        $this->listener()->onSubmit($this->dc());
        $this->requestStack->pop();

        // Contao resets its messages here
        $this->messages = [];
        $this->openSendList();
        $this->openSendList();

        $this->assertSame(['MSC.nlNoDate'], $this->messages);
    }

    private function openSendList(): void
    {
        $request = new Request(['table' => 'tl_newsletter', 'id' => 1]);
        $request->setSession($this->session);
        $this->requestStack->push($request);
        $this->listener()->onLoad();
        $this->requestStack->pop();
    }

    private function assertClickRefused(): void
    {
        $this->messages = [];

        try {
            $this->openSendPage(['token' => 'current'], 'current');
            $this->fail('The manual send must not start');
        } catch (RedirectResponseException) {
        }

        $this->assertSame(['MSC.nlSendBlockedMeanwhile'], $this->messages);
    }

    private function untickTest(array $fields = []): void
    {
        $listener = $this->listener();
        $listener->onSaveTestOnly('', $this->dc());
        $this->db->update('tl_newsletter', ['sendTestOnly' => 0, ...$fields], ['id' => 1]);
        $listener->onSubmit($this->dc());
    }

    private function openForm(string $method): void
    {
        $this->requestStack->push(new Request(['table' => 'tl_newsletter', 'act' => 'edit', 'id' => 1], server: ['REQUEST_METHOD' => $method]));
        $this->listener()->onLoad();
        $this->requestStack->pop();
    }

    public function testShowsTheStoredMarkerInTheLanguageOfTheUser(): void
    {
        $this->issue(['sent' => 1, 'sendState' => 'dryrun', 'sendTestOnly' => 1, 'sendError' => DbalSendStorage::STOPPED_BEFORE_TEST]);

        $request = new Request(['table' => 'tl_newsletter', 'act' => 'edit', 'id' => 1]);
        $this->requestStack->push($request);
        $this->listener()->onLoad();
        $this->requestStack->pop();

        $this->assertContains('MSC.nlStoppedBeforeTest', $this->messages);
        $this->assertNotContains(DbalSendStorage::STOPPED_BEFORE_TEST, $this->messages);
    }

    /**
     * As on the live site after the update: approved, idle, "0 of 5" from 0.9.7.
     */
    public function testTheIssueWhichIsScheduledNowGoesOutUnchanged(): void
    {
        $this->issue(['sendTotal' => 5]);

        $this->cron();

        $this->assertCount(7, $this->mails);
        $this->assertSame('sent', $this->row()['sendState']);
    }

    public function testAManualSendAfterAPureTestIsNotTakenForAPartlySentOne(): void
    {
        $this->issue(['sendTestOnly' => 1, 'sendState' => 'dryrun']);

        $this->sendByHand();
        $this->assertSame(['idle', 0], [$this->row()['sendState'], (int) $this->row()['sendApproved']], 'At once, the list must not promise a send');

        $this->save();

        $this->assertState('idle', 0, 0);
    }

    protected function tearDown(): void
    {
        // A failed test must not leave its locks to the next one
        while (isset($this->db) && $this->db->isTransactionActive()) {
            $this->db->rollBack();
        }
    }

    private function partlySent(array $data): void
    {
        $this->issue(['sent' => 1, 'sendState' => 'failed', 'sendDone' => 3, 'sendTotal' => 7, ...$data]);
        $this->log(3);
    }

    private function issue(array $data): void
    {
        $this->db->insert('tl_newsletter', ['id' => 1, ...$data]);
    }

    private function log(int $count): void
    {
        foreach (range(1, $count) as $number) {
            $this->db->insert('tl_newsletter_send_log', ['pid' => 1, 'recipient' => "reader$number@example.com", 'tstamp' => 1]);
        }
    }

    private function row(): array
    {
        return $this->db->fetchAssociative('SELECT * FROM tl_newsletter WHERE id=1');
    }

    private function assertState(string $state, int $done, int $total): void
    {
        $row = $this->row();

        $this->assertSame([$state, $done, $total], [$row['sendState'], (int) $row['sendDone'], (int) $row['sendTotal']]);
    }

    private function press(string $action, array $query = []): void
    {
        $this->requestStack->push(new Request([...$query, 'rt' => 'token']));

        $security = $this->createStub(Security::class);
        $security->method('isGranted')->willReturn(true);

        $tokens = $this->createStub(CsrfTokenManagerInterface::class);
        $tokens->method('isTokenValid')->willReturn(true);

        $actions = new NewsletterActions(
            $this->db,
            $this->framework(),
            $security,
            $this->requestStack,
            $tokens,
            $this->translator(),
            $this->createStub(NewsletterRenderer::class),
            (new \ReflectionClass(MailLinter::class))->newInstanceWithoutConstructor(),
            (new \ReflectionClass(MailImageFactory::class))->newInstanceWithoutConstructor(),
            'contao_csrf_token',
            $this->status,
        );

        try {
            $actions->$action($this->dc());
        } catch (RedirectResponseException) {
        }

        $this->requestStack->pop();
    }

    private function reset(array $data, int $logged): void
    {
        $this->db->executeStatement('DELETE FROM tl_newsletter');
        $this->db->executeStatement('DELETE FROM tl_newsletter_send_log');
        $this->issue(['id' => 1, ...$data]);

        if ($logged) {
            $this->log($logged);
        }
    }

    private function snapshot(): array
    {
        return [$this->row(), $this->db->fetchAllAssociative('SELECT * FROM tl_newsletter_send_log ORDER BY recipient')];
    }

    private function restore(array $snapshot): void
    {
        [$row, $log] = $snapshot;
        $this->reset($row, 0);

        foreach ($log as $entry) {
            $this->db->insert('tl_newsletter_send_log', $entry);
        }
    }

    private function save(array $fields = []): void
    {
        if ($fields) {
            $this->db->update('tl_newsletter', $fields, ['id' => 1]);
        }

        $this->listener()->onSubmit($this->dc());
    }

    private function cron(AlertInterface|null $alert = null): void
    {
        $dispatcher = $this->createStub(DispatcherInterface::class);
        $dispatcher->method('dispatch')->willReturnCallback(function (Issue $issue, \Closure $batch): void {
            $batch(function (array $recipient): string {
                $this->mails[] = $recipient['email'];

                return DispatcherInterface::SENT;
            });
        });

        $config = ['batch_size' => 50, 'web_batch_size' => 10, 'web_time_budget' => 10, 'failure_threshold' => 5, 'skip_inactive_members' => true, 'log_retention_days' => 30000];
        $runner = new ScheduledSendRunner(new DbalSendStorage($this->db), $dispatcher, $alert ?? $this->createStub(AlertInterface::class), new NullLogger(), new NativeClock(), $config);
        $runner->run(time());
    }

    /**
     * The request with which core sends, after which it marks the issue as sent.
     */
    private function sendByHand(): void
    {
        $this->openSendPage();
        $this->openSendPage(['token' => 'current'], 'current');
        $this->db->update('tl_newsletter', ['sent' => 1], ['id' => 1]);
    }

    private function openSendPage(array $query = [], string $token = ''): void
    {
        $request = new Request([...$query, 'table' => 'tl_newsletter', 'key' => 'send', 'id' => 1]);
        $this->session ??= new Session(new MockArraySessionStorage());
        $request->setSession($this->session);
        $request->getSession()->set('tl_newsletter_send', $token);
        $this->requestStack->push($request);

        try {
            $this->listener()->onLoad();
        } finally {
            $this->requestStack->pop();
        }
    }

    private function listener(): NewsletterDcaListener
    {
        return new NewsletterDcaListener($this->db, $this->framework(), $this->requestStack, $this->translator(), $this->createStub(Cron::class), $this->status);
    }

    private function framework(): ContaoFramework
    {
        $framework = $this->createStub(ContaoFramework::class);
        $messages = $this->createStub(Adapter::class);
        $messages->method('__call')->willReturnCallback(function (string $method, array $arguments): void {
            $this->messages[] = $arguments[0];
        });
        $framework->method('getAdapter')->willReturn($messages);

        return $framework;
    }

    private function translator(): TranslatorInterface
    {
        $translator = $this->createStub(TranslatorInterface::class);
        $translator->method('trans')->willReturnArgument(0);

        return $translator;
    }

    private function dc(): DataContainer
    {
        $dc = $this->createStub(DataContainer::class);
        $dc->method('__get')->willReturn(1);

        return $dc;
    }
}
