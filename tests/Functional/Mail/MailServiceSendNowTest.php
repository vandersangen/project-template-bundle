<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Mail;

use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\Exception\RfcComplianceException;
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
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function (Email $email) use (&$sent): void {
            $sent[] = $email;
        });
        $this->queueService->expects(self::never())->method('dispatch');

        $service = $this->createService($transport);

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
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willThrowException(new TransportException('down'));
        $service = $this->createService($transport);

        try {
            $service->sendNow('Je inlogcode', '<p>123456</p>', ['b@example.nl'], '<p>••••••</p>');
            self::fail('Expected a TransportException.');
        } catch (TransportException) {
            $stored = $this->mailRepository->findOneBy(['title' => 'Je inlogcode'], ['id' => 'DESC']);
            self::assertSame(MailStatus::FAILED, $stored->getStatus());
            self::assertSame('<p>••••••</p>', $stored->getBody());
        }
    }

    public function testSendNowWithAnInvalidAddressStoresNoMail(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::never())->method('send');
        $service = $this->createService($transport);
        $title = sprintf('Ongeldig adres %s', uniqid());

        try {
            $service->sendNow($title, '<p>123456</p>', ['not an address'], '<p>••••••</p>');
            self::fail('Expected an RfcComplianceException.');
        } catch (RfcComplianceException) {
            self::assertNull($this->mailRepository->findOneBy(['title' => $title]));
        }
    }

    public function testSendNowMarksFailedOnAnyErrorOfTheTransport(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willThrowException(new RuntimeException('misconfigured'));
        $service = $this->createService($transport);
        $title = sprintf('Andere fout %s', uniqid());

        try {
            $service->sendNow($title, '<p>123456</p>', ['c@example.nl'], '<p>••••••</p>');
            self::fail('Expected a RuntimeException.');
        } catch (RuntimeException) {
            $stored = $this->mailRepository->findOneBy(['title' => $title]);
            self::assertSame(MailStatus::FAILED, $stored?->getStatus());
        }
    }

    private function createService(TransportInterface $transport): MailService
    {
        return new MailService(
            $this->queueService,
            $this->mailRepository,
            'noreply@example.com',
            $transport,
            new MailEmailFactory(),
        );
    }
}
