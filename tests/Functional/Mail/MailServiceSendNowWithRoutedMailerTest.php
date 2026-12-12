<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Mail;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Messenger\Transport\InMemory\InMemoryTransport;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Mail\Enum\MailStatus;
use VanDerSangen\ProjectTemplateBundle\Mail\Repository\MailRepository;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailEmailFactory;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailService;
use VanDerSangen\ProjectTemplateBundle\Queue\Service\QueueService;
use VanDerSangen\ProjectTemplateBundle\Tests\App\RoutedMailerTestKernel;

/**
 * A project that routes SendEmailMessage to an async transport: sendNow() still sends at once, through the transport,
 * and the mail with the code never lands in the messenger queue.
 */
class MailServiceSendNowWithRoutedMailerTest extends KernelTestCase
{
    protected static function getKernelClass(): string
    {
        return RoutedMailerTestKernel::class;
    }

    protected function setUp(): void
    {
        self::bootKernel();
    }

    public function testTheRoutedMailerOnlyQueuesAMail(): void
    {
        $email = (new Email())
            ->from('noreply@example.com')
            ->to('queued@example.nl')
            ->subject('Queued')
            ->html('<p>x</p>');

        static::getContainer()->get(MailerInterface::class)->send($email);

        self::assertCount(1, $this->asyncTransport()->getSent());
    }

    public function testSendNowSendsThroughTheTransportAndQueuesNothing(): void
    {
        $mailService = static::getContainer()->get(MailService::class);

        $mail = $mailService->sendNow('Je inlogcode', '<p>123456</p>', ['routed@example.nl'], '<p>••••••</p>');

        self::assertCount(0, $this->asyncTransport()->getSent());
        self::assertEmailCount(1);
        self::assertFalse(self::getMailerEvent(0)->isQueued());
        self::assertStringContainsString('123456', (string) self::getMailerMessage(0)?->getHtmlBody());

        $stored = static::getContainer()->get(MailRepository::class)->find($mail->getId());
        self::assertSame(MailStatus::SENT, $stored->getStatus());
        self::assertSame('<p>••••••</p>', $stored->getBody());
    }

    public function testSendNowMarksFailedAndRethrowsWhenTheTransportFails(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willThrowException(new TransportException('Connection refused.'));
        $mailRepository = static::getContainer()->get(MailRepository::class);
        $mailService = new MailService(
            $this->createMock(QueueService::class),
            $mailRepository,
            'noreply@example.com',
            $transport,
            new MailEmailFactory(),
        );

        try {
            $mailService->sendNow('Je inlogcode', '<p>123456</p>', ['routed-fail@example.nl'], '<p>••••••</p>');
            self::fail('Expected a TransportException.');
        } catch (TransportException) {
            $stored = $mailRepository->findOneBy(['title' => 'Je inlogcode'], ['id' => 'DESC']);
            self::assertSame(MailStatus::FAILED, $stored->getStatus());
            self::assertSame('<p>••••••</p>', $stored->getBody());
        }

        self::assertCount(0, $this->asyncTransport()->getSent());
    }

    private function asyncTransport(): InMemoryTransport
    {
        $transport = static::getContainer()->get('messenger.transport.async');
        self::assertInstanceOf(InMemoryTransport::class, $transport);

        return $transport;
    }
}
