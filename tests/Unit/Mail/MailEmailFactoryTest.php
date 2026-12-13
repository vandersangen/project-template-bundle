<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Mail;

use PHPUnit\Framework\TestCase;
use VanDerSangen\ProjectTemplateBundle\Mail\Entity\Mail;
use VanDerSangen\ProjectTemplateBundle\Mail\Service\MailEmailFactory;

class MailEmailFactoryTest extends TestCase
{
    public function testTheEmailOfAStoredMailHasItsAddressesAndTheGivenBody(): void
    {
        $mail = new Mail();
        $mail->setSender('noreply@example.com');
        $mail->setReceiver(['to@example.com']);
        $mail->setCc(['cc@example.com']);
        $mail->setBcc(['bcc@example.com']);
        $mail->setTitle('Je inlogcode');
        $mail->setBody('<p>••••••</p>');

        $email = new MailEmailFactory()->emailForStoredMail($mail, '<p>123456</p>');

        $this->assertSame('noreply@example.com', $email->getFrom()[0]->getAddress());
        $this->assertSame('to@example.com', $email->getTo()[0]->getAddress());
        $this->assertSame('cc@example.com', $email->getCc()[0]->getAddress());
        $this->assertSame('bcc@example.com', $email->getBcc()[0]->getAddress());
        $this->assertSame('Je inlogcode', $email->getSubject());
        $this->assertSame('<p>123456</p>', $email->getHtmlBody());
    }
}
