<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Mail\Service;

use Symfony\Component\Mime\Email;
use VanDerSangen\ProjectTemplateBundle\Mail\Entity\Mail;

/**
 * Turns a row of the mails table (Mail) into what the mailer sends (Email). The queue sends only what is stored, and
 * sendNow() sends another body than it stores (a two-factor code, stored masked), so both build the Email here.
 */
class MailEmailFactory
{
    /**
     * Builds the Symfony email for a stored mail, with the given HTML body (which may differ from the stored one).
     *
     * @param Mail   $mail     The stored mail: sender, addresses, subject and attachments.
     * @param string $htmlBody The HTML to send.
     *
     * @return Email What the mailer sends.
     */
    public function emailForStoredMail(Mail $mail, string $htmlBody): Email
    {
        $email = new Email()
            ->from($mail->getSender())
            ->subject($mail->getTitle())
            ->html($htmlBody);

        foreach ($mail->getReceiver() as $recipient) {
            $email->addTo($recipient);
        }

        foreach ($mail->getCc() ?? [] as $ccAddress) {
            $email->addCc($ccAddress);
        }

        foreach ($mail->getBcc() ?? [] as $bccAddress) {
            $email->addBcc($bccAddress);
        }

        foreach ($mail->getAttachments() ?? [] as $attachment) {
            // Inline (base64-encoded) content takes precedence over a path so
            // attachments can live in the database without touching the disk.
            $content = $attachment['content'] ?? null;

            if (is_string($content) && $content !== '') {
                $decoded = base64_decode($content, true);

                if ($decoded !== false) {
                    $email->attach(
                        $decoded,
                        $attachment['filename'] ?? null,
                        $attachment['mime'] ?? null,
                    );
                }

                continue;
            }

            $path = $attachment['path'] ?? null;

            if (!is_string($path) || !is_file($path)) {
                continue;
            }

            $email->attachFromPath(
                $path,
                $attachment['filename'] ?? null,
                $attachment['mime'] ?? null,
            );
        }

        return $email;
    }
}
