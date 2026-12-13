<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Queue\Handler;

use VanDerSangen\ProjectTemplateBundle\Mail\Entity\Mail;
use VanDerSangen\ProjectTemplateBundle\Mail\Enum\MailStatus;
use VanDerSangen\ProjectTemplateBundle\Mail\Repository\MailRepository;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailEmailFactory;
use VanDerSangen\ProjectTemplateBundle\Queue\Message\SendMailMessage;
use DateTimeImmutable;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Messenger\Attribute\AsMessageHandler;

#[AsMessageHandler]
class SendMailMessageHandler implements AsyncMessageHandlerInterface
{
    public function __construct(
        private readonly MailerInterface $mailer,
        private readonly MailRepository $mailRepository,
        private readonly MailEmailFactory $mailEmailFactory,
    ) {
    }

    public function __invoke(SendMailMessage $message): void
    {
        $mail = $this->mailRepository->find($message->getMailId());
        if (!$mail instanceof Mail) {
            throw new \RuntimeException(sprintf('Mail with ID %d not found.', $message->getMailId()));
        }

        if ($mail->getStatus() === MailStatus::SENT) {
            return;
        }

        $email = $this->mailEmailFactory->emailForStoredMail($mail, $mail->getBody());

        $this->mailer->send($email);

        $mail->setStatus(MailStatus::SENT);
        $mail->setSentAt(new DateTimeImmutable());

        $this->mailRepository->save($mail, true);
    }
}
