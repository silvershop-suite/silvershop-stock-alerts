<?php

declare(strict_types=1);

namespace SilverShop\StockAlerts\Tests\Support;

use SilverStripe\Dev\TestOnly;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

/**
 * A mail server that refuses one address, or all of them. With $during it takes the email, but something happens meanwhile.
 */
class BrokenMailer implements MailerInterface, TestOnly
{
    public int $tries = 0;

    public ?\Closure $during = null;

    public function __construct(public readonly MailerInterface $mailer, private readonly string $onlyFor = '')
    {
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): void
    {
        $this->tries++;
        if ($this->during) {
            $during = $this->during;
            $this->during = null;
            $during();
        } elseif (!$this->onlyFor || ($message instanceof Email && $message->getTo()[0]->getAddress() === $this->onlyFor)) {
            throw new TransportException('Connection refused');
        }
        $this->mailer->send($message, $envelope);
    }
}
