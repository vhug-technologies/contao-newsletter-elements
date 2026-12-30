<?php

declare(strict_types=1);

namespace VHUG\NewsletterElementsBundle\Tests\ScheduledSend;

use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\RawMessage;

class RecordingTransport implements TransportInterface
{
    public array $sent = [];

    public TransportException|null $exception = null;

    public function __construct(private readonly string $name)
    {
    }

    public function send(RawMessage $message, Envelope|null $envelope = null): SentMessage|null
    {
        if ($this->exception) {
            throw $this->exception;
        }

        $this->sent[] = $message;

        return null;
    }

    public function __toString(): string
    {
        return $this->name;
    }
}
