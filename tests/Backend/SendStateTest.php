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
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Security\Csrf\CsrfTokenManagerInterface;
use Symfony\Contracts\Translation\TranslatorInterface;
use VHUG\NewsletterElementsBundle\Backend\NewsletterActions;
use VHUG\NewsletterElementsBundle\Backend\SendStatus;
use VHUG\NewsletterElementsBundle\EventListener\NewsletterDcaListener;
use VHUG\NewsletterElementsBundle\Rendering\MailImageFactory;
use VHUG\NewsletterElementsBundle\Rendering\MailLinter;
use VHUG\NewsletterElementsBundle\Rendering\NewsletterRenderer;
use VHUG\NewsletterElementsBundle\ScheduledSend\DbalSendStorage;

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

    protected function setUp(): void
    {
        if (!$url = getenv('TEST_DATABASE_URL')) {
            $this->markTestSkipped('Set TEST_DATABASE_URL to an empty database');
        }

        $this->db = DriverManager::getConnection((new DsnParser(['mysql' => 'pdo_mysql']))->parse($url));

        foreach (['tl_newsletter', 'tl_newsletter_channel', 'tl_newsletter_recipients', 'tl_newsletter_send_log', 'tl_content'] as $table) {
            $this->db->executeStatement("DROP TABLE IF EXISTS $table");
        }

        $this->db->executeStatement("CREATE TABLE tl_newsletter (id INT PRIMARY KEY, pid INT DEFAULT 1, sent INT DEFAULT 0, sendApproved INT DEFAULT 1, sendTestOnly INT DEFAULT 0, sendState VARCHAR(16) DEFAULT 'idle', sendLock INT DEFAULT 0, sendDone INT DEFAULT 0, sendTotal INT DEFAULT 0, sendError VARCHAR(255) DEFAULT '')");
        $this->db->executeStatement('CREATE TABLE tl_newsletter_channel (id INT PRIMARY KEY, title VARCHAR(255), nl_testRecipients VARCHAR(255))');
        $this->db->executeStatement('CREATE TABLE tl_newsletter_recipients (pid INT, email VARCHAR(255), active INT DEFAULT 1)');
        $this->db->executeStatement('CREATE TABLE tl_newsletter_send_log (pid INT, recipient VARCHAR(255), tstamp INT, UNIQUE (pid, recipient))');
        $this->db->executeStatement("CREATE TABLE tl_content (pid INT, ptable VARCHAR(64), tstamp INT, invisible INT, start VARCHAR(10), stop VARCHAR(10))");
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
        $this->partlySent(['sendTestOnly' => 1, 'sendState' => 'dryrun', 'sendDone' => 0, 'sendTotal' => 2]);

        $this->save();

        $this->assertState('failed', 3, 7);
    }

    public function testNoManualSendAfterTheTestOfAPartlySentIssue(): void
    {
        $this->partlySent(['sendTestOnly' => 1, 'sendState' => 'dryrun']);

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

    public function testAManualSendAfterAPureTestIsNotTakenForAPartlySentOne(): void
    {
        $this->issue(['sendTestOnly' => 1, 'sendState' => 'dryrun']);

        $this->openSendPage(['token' => 'x']);
        $this->db->update('tl_newsletter', ['sent' => 1], ['id' => 1]);
        $this->save();

        $this->assertSame('idle', $this->row()['sendState']);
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

    private function save(): void
    {
        $this->listener()->onSubmit($this->dc());
    }

    private function openSendPage(array $query = []): void
    {
        $this->requestStack->push(new Request([...$query, 'table' => 'tl_newsletter', 'key' => 'send', 'id' => 1]));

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
        $framework->method('getAdapter')->willReturn($this->createStub(Adapter::class));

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
