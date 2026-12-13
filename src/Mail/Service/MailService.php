<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Mail\Service;

use DateTimeImmutable;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Symfony\Component\Mime\Exception\RfcComplianceException;
use Throwable;
use VanDerSangen\ProjectTemplateBundle\Mail\Entity\Mail;
use VanDerSangen\ProjectTemplateBundle\Mail\Enum\MailStatus;
use VanDerSangen\ProjectTemplateBundle\Mail\Repository\MailRepository;
use VanDerSangen\ProjectTemplateBundle\Mail\Template\DefaultMailTemplate;
use VanDerSangen\ProjectTemplateBundle\Queue\Message\SendMailMessage;
use VanDerSangen\ProjectTemplateBundle\Queue\Service\QueueService;

class MailService
{
    /**
     * @param QueueService       $queueService     Queues the mails that can wait.
     * @param MailRepository     $mailRepository   Stores the mails.
     * @param string             $senderEmail      The default sender.
     * @param TransportInterface $transport        The mailer transports (`mailer.transports`), used by sendNow() to
     *                                             send past any Messenger routing of SendEmailMessage.
     * @param MailEmailFactory   $mailEmailFactory Turns a stored mail into an Email.
     */
    public function __construct(
        private readonly QueueService $queueService,
        private readonly MailRepository $mailRepository,
        private readonly string $senderEmail,
        private readonly TransportInterface $transport,
        private readonly MailEmailFactory $mailEmailFactory,
    ) {
    }

    /**
     * @param string                                                                                    $title
     * @param string                                                                                    $body
     * @param array<int, string>                                                                        $receiver
     * @param string|null                                                                               $sender
     * @param array<int, string>|null                                                                   $cc
     * @param array<int, string>|null                                                                   $bcc
     * @param array<int, array{path?: string, content?: string, filename: string, mime?: string}>|null $attachments
     */
    public function createMail(
        string $title,
        string $body,
        array $receiver,
        ?string $sender = null,
        ?array $cc = null,
        ?array $bcc = null,
        ?array $attachments = null,
    ): Mail {
        $mail = $this->newPendingMail($title, $body, $receiver, $sender, $cc, $bcc, $attachments);
        $this->mailRepository->save($mail, true);
        return $mail;
    }

    public function loadTemplate(string $templateName): string
    {
        return DefaultMailTemplate::load($templateName);
    }

    public function renderTemplate(string $template, array $parameters = []): string
    {
        $content = $template;
        foreach ($parameters as $key => $value) {
            $content = str_replace('{{ ' . $key . ' }}', (string) $value, $content);
        }
        return $content;
    }

    public function createFromTemplate(
        string $title,
        string $templateName,
        array $templateParameters,
        array $receiver,
        ?string $sender = null,
        ?array $cc = null,
        ?array $bcc = null,
    ): Mail {
        $template = $this->loadTemplate($templateName);
        $body = $this->renderTemplate($template, $templateParameters);
        return $this->createMail($title, $body, $receiver, $sender, $cc, $bcc);
    }

    public function send(Mail $mail): void
    {
        $this->queueService->dispatch(new SendMailMessage($mail->getId()));
    }

    /**
     * Sends a mail at once, not through the queue, for mails that cannot wait (a login code). The mail is stored
     * with $storedBody, so a secret in $body never lands readable in the database.
     *
     * It sends through the transport, not MailerInterface: a project that routes SendEmailMessage to an async
     * transport would otherwise put the Email with the secret in its messenger queue, and a mail that was only
     * queued would be marked sent.
     *
     * The Email is built before the mail is stored, so an address that is not valid stores nothing. Any error of the
     * transport marks the stored mail failed, so no mail stays pending.
     *
     * @param string             $title
     * @param string             $body       The HTML that is actually sent.
     * @param array<int, string> $receiver
     * @param string             $storedBody The HTML kept in the mails table.
     *
     * @throws RfcComplianceException      When an address is not valid; nothing is stored then.
     * @throws TransportExceptionInterface When the transport cannot send; the mail is then marked failed.
     * @throws Throwable                   When anything else fails while sending; the mail is then marked failed.
     */
    public function sendNow(string $title, string $body, array $receiver, string $storedBody): Mail
    {
        $mail = $this->newPendingMail($title, $storedBody, $receiver);
        $email = $this->mailEmailFactory->emailForStoredMail($mail, $body);
        $this->mailRepository->save($mail, true);

        try {
            $this->transport->send($email);
        } catch (Throwable $exception) {
            $mail->setStatus(MailStatus::FAILED);
            $this->mailRepository->save($mail, true);

            throw $exception;
        }

        $mail->setStatus(MailStatus::SENT);
        $mail->setSentAt(new DateTimeImmutable());
        $this->mailRepository->save($mail, true);

        return $mail;
    }

    /**
     * @param string                                                                                    $title
     * @param string                                                                                    $body
     * @param array<int, string>                                                                        $receiver
     * @param string|null                                                                               $sender
     * @param array<int, string>|null                                                                   $cc
     * @param array<int, string>|null                                                                   $bcc
     * @param array<int, array{path?: string, content?: string, filename: string, mime?: string}>|null $attachments
     */
    public function createAndSend(
        string $title,
        string $body,
        array $receiver,
        ?string $sender = null,
        ?array $cc = null,
        ?array $bcc = null,
        ?array $attachments = null,
    ): Mail {
        $mail = $this->createMail($title, $body, $receiver, $sender, $cc, $bcc, $attachments);
        $this->send($mail);
        return $mail;
    }

    public function createFromTemplateAndSend(
        string $title,
        string $templateName,
        array $templateParameters,
        array $receiver,
        ?string $sender = null,
        ?array $cc = null,
        ?array $bcc = null,
    ): Mail {
        $mail = $this->createFromTemplate($title, $templateName, $templateParameters, $receiver, $sender, $cc, $bcc);
        $this->send($mail);
        return $mail;
    }

    /**
     * @param string                                                                                    $title
     * @param string                                                                                    $body
     * @param array<int, string>                                                                        $receiver
     * @param string|null                                                                               $sender
     * @param array<int, string>|null                                                                   $cc
     * @param array<int, string>|null                                                                   $bcc
     * @param array<int, array{path?: string, content?: string, filename: string, mime?: string}>|null $attachments
     *
     * @return Mail A pending mail, not stored yet.
     */
    private function newPendingMail(
        string $title,
        string $body,
        array $receiver,
        ?string $sender = null,
        ?array $cc = null,
        ?array $bcc = null,
        ?array $attachments = null,
    ): Mail {
        $mail = new Mail();
        $mail->setSender($sender ?? $this->senderEmail);
        $mail->setReceiver($receiver);
        $mail->setCc($cc);
        $mail->setBcc($bcc);
        $mail->setTitle($title);
        $mail->setBody($body);
        $mail->setAttachments($attachments);
        $mail->setStatus(MailStatus::PENDING);

        return $mail;
    }
}
