<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\ScheduledSend;

use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Mailer\MailerInterface;

/**
 * The service container as the legacy classes of Contao see it while a mail of the
 * scheduled send is built and sent: "mailer" is the direct mailer, everything else
 * is passed on. No service is replaced, only what System::getContainer() returns.
 */
class MailerContainer implements ContainerInterface
{
    public function __construct(
        private readonly ContainerInterface $container,
        private readonly MailerInterface $mailer,
    ) {
    }

    public function get(string $id, int $invalidBehavior = self::EXCEPTION_ON_INVALID_REFERENCE): object|null
    {
        return 'mailer' === $id ? $this->mailer : $this->container->get($id, $invalidBehavior);
    }

    public function has(string $id): bool
    {
        return 'mailer' === $id || $this->container->has($id);
    }

    public function set(string $id, object|null $service): void
    {
        $this->container->set($id, $service);
    }

    public function initialized(string $id): bool
    {
        return 'mailer' === $id || $this->container->initialized($id);
    }

    public function getParameter(string $name): array|bool|string|int|float|\UnitEnum|null
    {
        return $this->container->getParameter($name);
    }

    public function hasParameter(string $name): bool
    {
        return $this->container->hasParameter($name);
    }

    public function setParameter(string $name, array|bool|string|int|float|\UnitEnum|null $value): void
    {
        $this->container->setParameter($name, $value);
    }
}
