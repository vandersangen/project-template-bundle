<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Mail\DefaultTwoFactorCodeMailRenderer;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

class DefaultTwoFactorCodeMailRendererTest extends TestCase
{
    private const string NOT_YOU = 'Was jij dit niet?';
    private const string USER_URL = 'https://example.com/wachtwoord-vergeten?bron=mail&amp;x=1';
    private const string SUPER_ADMIN_URL = 'https://example.com/superbeheer/wachtwoord';

    public function testSubjectNeverContainsTheCode(): void
    {
        $mail = $this->renderer()->render($this->user(), TwoFactorPurpose::LOGIN, '482913', 10);

        $this->assertSame('Je inlogcode', $mail->subject);
        $this->assertStringNotContainsString('482913', $mail->subject);
    }

    public function testHtmlContainsCodeAndMinutes(): void
    {
        $mail = $this->renderer()->render($this->user(), TwoFactorPurpose::LOGIN, '482913', 12);

        $this->assertStringContainsString('482913', $mail->html);
        $this->assertStringContainsString('12 minuten', $mail->html);
        $this->assertStringNotContainsString('{{', $mail->html);
    }

    public function testALoginCodeLinksToThePasswordResetOfTheProject(): void
    {
        $mail = $this->renderer()->render($this->user(), TwoFactorPurpose::LOGIN, '482913', 10);

        $this->assertStringContainsString(
            sprintf(
                '%s <a href="%s">Verander dan je wachtwoord</a>: er is geprobeerd in te loggen op je account.',
                self::NOT_YOU,
                self::USER_URL,
            ),
            $mail->html,
        );
    }

    public function testWithoutAUrlTheLineHasNoLink(): void
    {
        $mail = new DefaultTwoFactorCodeMailRenderer(null, null)
            ->render($this->user(), TwoFactorPurpose::LOGIN, '482913', 10);

        $this->assertStringContainsString(
            'Was jij dit niet? Verander dan je wachtwoord: er is geprobeerd in te loggen op je account.',
            $mail->html,
        );
        $this->assertStringNotContainsString('<a ', $mail->html);
    }

    public function testASuperAdminGetsTheSuperAdminUrl(): void
    {
        $mail = $this->renderer()->render(new SuperAdminUser(), TwoFactorPurpose::LOGIN, '482913', 10);

        $this->assertStringContainsString(sprintf('<a href="%s">', self::SUPER_ADMIN_URL), $mail->html);
    }

    public function testASuperAdminWithoutASuperAdminUrlGetsNoLink(): void
    {
        $mail = new DefaultTwoFactorCodeMailRenderer('https://example.com/wachtwoord-vergeten', null)
            ->render(new SuperAdminUser(), TwoFactorPurpose::LOGIN, '482913', 10);

        $this->assertStringContainsString(self::NOT_YOU, $mail->html);
        $this->assertStringNotContainsString('<a ', $mail->html);
    }

    /**
     * @return iterable<string, array{TwoFactorPurpose, string}>
     */
    public static function otherPurposes(): iterable
    {
        yield 'setup' => [TwoFactorPurpose::SETUP, 'Je code om tweestapsverificatie in te stellen'];
        yield 'confirm action' => [TwoFactorPurpose::CONFIRM_ACTION, 'Je bevestigingscode'];
        yield 'disable' => [TwoFactorPurpose::DISABLE, 'Je code om tweestapsverificatie uit te zetten'];
    }

    #[DataProvider('otherPurposes')]
    public function testOtherPurposesHaveNoLineAboutALogin(TwoFactorPurpose $purpose, string $subject): void
    {
        $mail = $this->renderer()->render($this->user(), $purpose, '482913', 10);

        $this->assertSame($subject, $mail->subject);
        $this->assertStringContainsString(sprintf('<title>%s</title>', $subject), $mail->html);
        $this->assertStringNotContainsString(self::NOT_YOU, $mail->html);
        $this->assertStringNotContainsString('<a ', $mail->html);
        $this->assertStringContainsString('482913', $mail->html);
    }

    private function renderer(): DefaultTwoFactorCodeMailRenderer
    {
        return new DefaultTwoFactorCodeMailRenderer(
            'https://example.com/wachtwoord-vergeten?bron=mail&x=1',
            self::SUPER_ADMIN_URL,
        );
    }

    private function user(): User
    {
        $user = new User();
        $user->setEmail('jane@example.com');

        return $user;
    }
}
