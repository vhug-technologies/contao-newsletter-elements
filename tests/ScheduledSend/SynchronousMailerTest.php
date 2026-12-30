<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\ScheduledSend;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\FileLocator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Definition;
use Symfony\Component\DependencyInjection\Loader\YamlFileLoader;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\Transports;
use Symfony\Component\Mime\Email;
use VHUG\NewsletterElementsBundle\ScheduledSend\SynchronousMailer;

/**
 * Compiles the bundle's mailer services against the two constructors which
 * Contao's mailer has had. The installed core only has one of them, so both are
 * stand-ins.
 */
class SynchronousMailerTest extends TestCase
{
    public static function constructorProvider(): iterable
    {
        yield 'Contao 5.7 and 6.0' => [false];
        yield 'Contao 6.1' => [true];
    }

    #[DataProvider('constructorProvider')]
    public function testSendsDirectlyThroughTheTransportOfTheChannel(bool $current): void
    {
        $container = $this->compile($current);

        $container->get(SynchronousMailer::class)->send($this->createMail('second'));

        $this->assertCount(0, $container->get('test.transport.main')->sent);
        $this->assertCount(1, $container->get('test.transport.second')->sent);
    }

    #[DataProvider('constructorProvider')]
    public function testReportsATransportError(bool $current): void
    {
        $container = $this->compile($current);
        $container->get('test.transport.main')->exception = new TransportException('Connection refused', 421);
        $mailer = $container->get(SynchronousMailer::class);

        try {
            $mailer->send($this->createMail('main'));
            $this->fail('The exception must be passed on');
        } catch (TransportException) {
        }

        $this->assertTrue($mailer->pullTransportError());
        $this->assertFalse($mailer->pullTransportError());
    }

    #[DataProvider('constructorProvider')]
    public function testARejectedAddressIsNoTransportError(bool $current): void
    {
        $container = $this->compile($current);
        $container->get('test.transport.main')->exception = new TransportException('Unknown user', 550);
        $mailer = $container->get(SynchronousMailer::class);

        try {
            $mailer->send($this->createMail('main'));
            $this->fail('The exception must be passed on');
        } catch (TransportException) {
        }

        $this->assertFalse($mailer->pullTransportError());
    }

    #[DataProvider('constructorProvider')]
    public function testDoesNotApplyTheOverrideFromAddress(bool $current): void
    {
        $container = $this->compile($current);

        $this->assertNull($container->get('vhug_newsletter_elements.mailer')->overrideFrom);
    }

    private function createMail(string $transport): Email
    {
        $mail = (new Email())->from('a@example.com')->to('b@example.com')->text('Hello');
        $mail->getHeaders()->addTextHeader('X-Transport', $transport);

        return $mail;
    }

    private function compile(bool $current): ContainerBuilder
    {
        $container = new ContainerBuilder();

        // Referenced by the bindings in services.yaml
        foreach (['vhug_newsletter_elements.theme', 'vhug_newsletter_elements.scheduled_send', 'kernel.project_dir', 'contao.csrf_token_name'] as $name) {
            $container->setParameter($name, []);
        }

        (new YamlFileLoader($container, new FileLocator(__DIR__.'/../../config')))->load('services.yaml');

        // Only the mailer services are under test, the rest would need a whole Contao
        foreach (array_keys($container->getDefinitions()) as $id) {
            if ('service_container' !== $id && SynchronousMailer::class !== $id && !str_starts_with($id, 'vhug_newsletter_elements.')) {
                $container->removeDefinition($id);
            }
        }

        foreach (array_keys($container->getAliases()) as $id) {
            if (str_starts_with($id, 'VHUG\\')) {
                $container->removeAlias($id);
            }
        }

        $container->getDefinition(SynchronousMailer::class)->setPublic(true);
        $container->getDefinition('vhug_newsletter_elements.mailer')->setPublic(true);

        foreach (['main', 'second'] as $name) {
            $container->register('test.transport.'.$name, RecordingTransport::class)->setArguments([$name])->setPublic(true);
        }

        $container->register('mailer.transports', Transports::class)->setArguments([[
            'main' => new Reference('test.transport.main'),
            'second' => new Reference('test.transport.second'),
        ]]);

        $container->register('mailer.mailer', \stdClass::class);
        $container->register('request_stack', RequestStack::class);
        $container->register('contao.mailer.available_transports', \stdClass::class);

        // The same arguments as in the core's services.yaml
        $arguments = [
            new Reference('contao.mailer.inner'),
            new Reference('contao.mailer.available_transports'),
            new Reference('request_stack'),
        ];

        if ($current) {
            $container->register('contao.framework', \stdClass::class);
            $container->register('contao.mailer.inline_image_embedder', \stdClass::class);
            $arguments[] = new Reference('contao.framework');
            $arguments[] = new Reference('contao.mailer.inline_image_embedder');
        }

        $contaoMailer = (new Definition($current ? CurrentContaoMailer::class : LegacyContaoMailer::class, $arguments))
            ->setDecoratedService('mailer.mailer')
            // Set by the core if "framework.mailer.override_from" is configured
            ->setArgument('$overrideFrom', 'override@example.com')
        ;

        $container->setDefinition('contao.mailer', $contaoMailer);
        $container->compile();

        return $container;
    }
}
