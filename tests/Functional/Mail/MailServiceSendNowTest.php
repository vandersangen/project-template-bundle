<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Mail;

use PHPUnit\Framework\MockObject\MockObject;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Mail\Enum\MailStatus;
use VanDerSangen\ProjectTemplateBundle\Mail\Repository\MailRepository;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailEmailFactory;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailService;
use VanDerSangen\ProjectTemplateBundle\Queue\Service\QueueService;

class MailServiceSendNowTest extends KernelTestCase
{
    private MailRepository $mailRepository;

    /**
     * @var QueueService&MockObject
     */
    private QueueService $queueService;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->mailRepository = static::getContainer()->get(MailRepository::class);
        $this->queueService = $this->createMock(QueueService::class);
    }

    public function testSendNowSendsTheRealBodyAndStoresTheMaskedOne(): void
    {
        $sent = [];
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('send')->willReturnCallback(static function (Email $email) use (&$sent): void {
            $sent[] = $email;
        });
        $this->queueService->expects(self::never())->method('dispatch');

        $service = $this->createService($mailer);

        $mail = $service->sendNow('Je inlogcode', '<p>123456</p>', ['a@example.nl'], '<p>••••••</p>');

        self::assertCount(1, $sent);
        self::assertStringContainsString('123456', (string) $sent[0]->getHtmlBody());
        self::assertSame('Je inlogcode', $sent[0]->getSubject());

        $stored = $this->mailRepository->find($mail->getId());
        self::assertSame('<p>••••••</p>', $stored->getBody());
        self::assertSame(MailStatus::SENT, $stored->getStatus());
        self::assertNotNull($stored->getSentAt());
    }

    public function testSendNowMarksFailedAndRethrowsOnTransportError(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $mailer->method('send')->willThrowException(new TransportException('down'));
        $service = $this->createService($mailer);

        try {
            $service->sendNow('Je inlogcode', '<p>123456</p>', ['b@example.nl'], '<p>••••••</p>');
            self::fail('Expected a TransportException.');
        } catch (TransportException) {
            $stored = $this->mailRepository->findOneBy(['title' => 'Je inlogcode'], ['id' => 'DESC']);
            self::assertSame(MailStatus::FAILED, $stored->getStatus());
            self::assertSame('<p>••••••</p>', $stored->getBody());
        }
    }

    private function createService(MailerInterface $mailer): MailService
    {
        return new MailService(
            $this->queueService,
            $this->mailRepository,
            'noreply@example.com',
            $mailer,
            new MailEmailFactory(),
        );
    }
}
