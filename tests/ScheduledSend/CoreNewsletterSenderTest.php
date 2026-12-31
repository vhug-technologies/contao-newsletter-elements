<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\ScheduledSend;

use Contao\Database\Result;
use Contao\NewsletterBundle\Event\SendNewsletterEvent;
use Contao\System;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\Container;
use Symfony\Component\EventDispatcher\EventDispatcher;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Session;
use Symfony\Component\HttpFoundation\Session\Storage\MockArraySessionStorage;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\Transports;
use VHUG\NewsletterElementsBundle\ScheduledSend\CoreNewsletterSender;
use VHUG\NewsletterElementsBundle\ScheduledSend\MailerBypassedException;
use VHUG\NewsletterElementsBundle\ScheduledSend\SynchronousMailer;

/**
 * Sends through the installed Contao\Newsletter class, without substitutes for the
 * methods which the scheduled send takes from it. A change of core in how it builds
 * or sends a mail shows up here, if the tests run against that version of core.
 *
 * Text only, because the HTML frame needs the templates of a whole installation.
 */
class CoreNewsletterSenderTest extends TestCase
{
    private \Closure|null $restore = null;

    private Container $container;

    private RecordingTransport $main;

    private RecordingTransport $second;

    private RecordingTransport $queue;

    protected function setUp(): void
    {
        $this->main = new RecordingTransport('main');
        $this->second = new RecordingTransport('second');
        $this->queue = new RecordingTransport('queue');

        $requestStack = new RequestStack();
        $request = new Request();
        $request->setSession(new Session(new MockArraySessionStorage()));
        $requestStack->push($request);

        $parser = new class {
            public function parse(string $text, array $tokens): string
            {
                return str_replace('##email##', $tokens['email'], $text);
            }
        };

        $this->container = new Container();
        $this->container->setParameter('kernel.charset', 'UTF-8');
        $this->container->setParameter('kernel.project_dir', \dirname(__DIR__, 2));
        $this->container->set('request_stack', $requestStack);
        $this->container->set('event_dispatcher', new EventDispatcher());
        $this->container->set('contao.string.simple_token_parser', $parser);
        $this->container->set('monolog.logger.contao.error', new NullLogger());
        $this->container->set('monolog.logger.contao.email', new NullLogger());

        // The mailer of the site, which may only queue the mail. It must not be used
        $this->container->set('mailer', new Mailer($this->queue));

        $previous = System::getContainer();
        $this->restore = static function () use ($previous): void {
            if (null !== $previous) {
                System::setContainer($previous);
            }
        };

        System::setContainer($this->container);
    }

    protected function tearDown(): void
    {
        ($this->restore)();
    }

    public function testHandsTheMailToTheDirectMailer(): void
    {
        $this->assertTrue($this->send());

        $this->assertCount(1, $this->main->sent);
        $this->assertCount(0, $this->queue->sent);

        $mail = $this->main->sent[0];

        $this->assertSame('reader@example.com', $mail->getTo()[0]->getAddress());
        $this->assertSame('news@example.com', $mail->getFrom()[0]->getAddress());
        $this->assertSame('News', $mail->getFrom()[0]->getName());
        $this->assertSame('Subject', $mail->getSubject());
        $this->assertSame('Hello reader@example.com', $mail->getTextBody());
        $this->assertStringContainsString('Channel%201', $mail->getHeaders()->get('List-Unsubscribe')->getBodyAsString());
        $this->assertCount(1, $mail->getAttachments());

        // Nothing stays replaced
        $this->assertSame($this->container, System::getContainer());
    }

    public function testUsesTheTransportOfTheChannel(): void
    {
        $this->send(['channelMailerTransport' => 'second']);

        $this->assertCount(0, $this->main->sent);
        $this->assertCount(1, $this->second->sent);
    }

    public function testTheTransportOfTheIssueWinsOverTheChannel(): void
    {
        $this->send(['channelMailerTransport' => 'second', 'mailerTransport' => 'main']);

        $this->assertCount(1, $this->main->sent);
        $this->assertCount(0, $this->second->sent);
    }

    public function testABrokenTransportIsReported(): void
    {
        $this->main->exception = new TransportException('Connection refused', 421);
        $mailer = $this->directMailer();

        $this->assertFalse($this->send(mailer: $mailer));
        $this->assertTrue($mailer->pullTransportError());
        $this->assertSame($this->container, System::getContainer());
    }

    public function testARejectedAddressIsReported(): void
    {
        $this->main->exception = new TransportException('Unknown user', 550);
        $mailer = $this->directMailer();

        $this->assertFalse($this->send(mailer: $mailer));
        $this->assertFalse($mailer->pullTransportError());
    }

    public function testRestoresTheContainerAfterAnError(): void
    {
        $this->container->get('event_dispatcher')->addListener(SendNewsletterEvent::class, function (): void {
            // Proves that the container is replaced at this moment
            $this->assertNotSame($this->container, System::getContainer());

            throw new \LogicException('A listener failed');
        });

        try {
            $this->send();
            $this->fail('The exception must be passed on');
        } catch (\LogicException) {
        }

        $this->assertSame($this->container, System::getContainer());
    }

    public function testStopsIfCoreDidNotUseTheDirectMailer(): void
    {
        $this->expectException(MailerBypassedException::class);
        $this->expectExceptionMessage('reader@example.com');

        $this->send(class: BypassingSender::class);
    }

    public function testARecipientSkippedByAListenerIsNoError(): void
    {
        $this->container->get('event_dispatcher')->addListener(
            SendNewsletterEvent::class,
            static fn (SendNewsletterEvent $event) => $event->setSkipSending(true),
        );

        $this->assertTrue($this->send());
        $this->assertCount(0, $this->main->sent);
        $this->assertCount(0, $this->queue->sent);
    }

    private function directMailer(): SynchronousMailer
    {
        return new SynchronousMailer(new Mailer(new Transports(['main' => $this->main, 'second' => $this->second])));
    }

    private function send(array $newsletter = [], SynchronousMailer|null $mailer = null, string $class = CoreNewsletterSender::class): bool
    {
        // Without the constructors, which need a database. prepare() needs one, too
        $sender = (new \ReflectionClass($class))->newInstanceWithoutConstructor();
        $properties = new \ReflectionClass(CoreNewsletterSender::class);

        $row = [
            'id' => 1, 'pid' => 1, 'subject' => 'Subject', 'sender' => 'news@example.com', 'senderName' => 'News',
            'sendText' => '1', 'externalImages' => '1', 'preheader' => '', 'template' => '',
            'mailerTransport' => '', 'channelMailerTransport' => '', ...$newsletter,
        ];

        $values = [
            'newsletter' => new Result([$row], ''),
            'attachments' => ['composer.json'],
            'text' => 'Hello ##email##',
            'html' => '',
            'mailer' => $mailer ?? $this->directMailer(),
        ];

        foreach ($values as $name => $value) {
            $properties->getProperty($name)->setValue($sender, $value);
        }

        return $sender->sendOne(['email' => 'reader@example.com', 'recipient' => 7]);
    }
}
