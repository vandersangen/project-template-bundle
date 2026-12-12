<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\DefaultTwoFactorCodeMailRenderer;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

class DefaultTwoFactorCodeMailRendererTest extends TestCase
{
    public function testSubjectNeverContainsTheCode(): void
    {
        $mail = new DefaultTwoFactorCodeMailRenderer()->render($this->user(), '482913', 10);

        $this->assertSame('Je inlogcode', $mail->subject);
        $this->assertStringNotContainsString('482913', $mail->subject);
    }

    public function testHtmlContainsCodeAndMinutes(): void
    {
        $mail = new DefaultTwoFactorCodeMailRenderer()->render($this->user(), '482913', 12);

        $this->assertStringContainsString('482913', $mail->html);
        $this->assertStringContainsString('12 minuten', $mail->html);
        $this->assertStringNotContainsString('{{', $mail->html);
    }

    private function user(): User
    {
        $user = new User();
        $user->setEmail('jane@example.com');

        return $user;
    }
}
