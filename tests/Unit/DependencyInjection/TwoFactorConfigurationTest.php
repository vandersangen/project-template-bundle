<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\DependencyInjection;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\Config\Definition\Processor;
use VanDerSangen\ProjectTemplateBundle\DependencyInjection\Configuration;

class TwoFactorConfigurationTest extends TestCase
{
    /**
     * @param array<string, mixed> $twoFactor The two_factor node as a project would configure it.
     *
     * @return array<string, mixed> The processed two_factor node.
     */
    private function process(array $twoFactor): array
    {
        $config = (new Processor())->processConfiguration(
            new Configuration(),
            [['mailer_sender' => 'a@example.com', 'two_factor' => $twoFactor]],
        );

        return $config['two_factor'];
    }

    public function testDefaultsAreOptionalForOneDefaultType(): void
    {
        $config = $this->process([]);

        $this->assertSame(['default' => ['mode' => 'optional']], $config['user_types']);
    }

    public function testEmailCodeDefaults(): void
    {
        $config = $this->process([]);

        $this->assertSame(
            [
                'length' => 6,
                'valid_minutes' => 10,
                'max_attempts' => 5,
                'resend_after_seconds' => 60,
                'max_per_hour' => 5,
                'password_reset_url' => null,
                'super_admin_password_reset_url' => null,
            ],
            $config['email_code'],
        );
    }

    public function testPasswordResetUrlsAreKept(): void
    {
        $config = $this->process([
            'email_code' => [
                'password_reset_url' => 'https://example.com/wachtwoord-vergeten',
                'super_admin_password_reset_url' => 'https://example.com/superbeheer/wachtwoord',
            ],
        ]);

        $this->assertSame('https://example.com/wachtwoord-vergeten', $config['email_code']['password_reset_url']);
        $this->assertSame(
            'https://example.com/superbeheer/wachtwoord',
            $config['email_code']['super_admin_password_reset_url'],
        );
    }

    public function testInvalidModeFailsContainerBuild(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['user_types' => ['member' => ['mode' => 'maybe']]]);
    }

    public function testInvalidUserTypeKeyFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['user_types' => ['Member' => ['mode' => 'off']]]);
    }

    public function testCodeLengthIsBounded(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['email_code' => ['length' => 5]]);
    }

    public function testCodeLengthStaysBelowTheLengthOfABackupCode(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        // A backup code is 10 hex characters; a 10-digit one would be taken for a mail code.
        $this->process(['email_code' => ['length' => 10]]);
    }

    public function testCodeLengthOfNineIsAccepted(): void
    {
        $config = $this->process(['email_code' => ['length' => 9]]);

        $this->assertSame(9, $config['email_code']['length']);
    }

    public function testBothMethodsAreAllowedByDefault(): void
    {
        $config = $this->process([]);

        $this->assertSame(['totp', 'email'], $config['methods']);
    }

    public function testAProjectCanAllowOneMethod(): void
    {
        $config = $this->process(['methods' => ['email']]);

        $this->assertSame(['email'], $config['methods']);
    }

    public function testAtLeastOneMethodIsAllowed(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['methods' => []]);
    }

    public function testAnUnknownMethodFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['methods' => ['sms']]);
    }

    public function testAUserTypeWithoutMethodsHasNoOverride(): void
    {
        $config = $this->process(['user_types' => ['member' => ['mode' => 'required']]]);

        // Empty means: the methods of two_factor.methods.
        $this->assertSame(['member' => ['mode' => 'required', 'methods' => []]], $config['user_types']);
    }

    public function testAUserTypeCanOverrideTheMethods(): void
    {
        $config = $this->process(['user_types' => ['member' => ['mode' => 'required', 'methods' => ['totp']]]]);

        $this->assertSame(['totp'], $config['user_types']['member']['methods']);
    }

    public function testAUserTypeOverrideAllowsAtLeastOneMethod(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['user_types' => ['member' => ['mode' => 'required', 'methods' => []]]]);
    }

    public function testVerifyLimitDefaultsToFiveAttemptsPerFiveMinutes(): void
    {
        $config = $this->process([]);

        $this->assertSame(['limit' => 5, 'interval' => '5 minutes'], $config['verify_limit']);
    }

    public function testVerifyLimitCanBeOverridden(): void
    {
        $config = $this->process(['verify_limit' => ['limit' => 10, 'interval' => '15 minutes']]);

        $this->assertSame(['limit' => 10, 'interval' => '15 minutes'], $config['verify_limit']);
    }

    public function testVerifyLimitPerAccountDefaultsToThirtyAttemptsPerHour(): void
    {
        $config = $this->process([]);

        $this->assertSame(['limit' => 30, 'interval' => '1 hour'], $config['verify_limit_per_account']);
    }

    public function testVerifyLimitPerAccountCanBeOverridden(): void
    {
        $config = $this->process(['verify_limit_per_account' => ['limit' => 50, 'interval' => '2 hours']]);

        $this->assertSame(['limit' => 50, 'interval' => '2 hours'], $config['verify_limit_per_account']);
    }

    public function testVerifyLimitPerAccountWithAnInvalidIntervalFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['verify_limit_per_account' => ['interval' => 'soon']]);
    }

    public function testVerifyLimitOfZeroFails(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['verify_limit' => ['limit' => 0]]);
    }

    public function testVerifyLimitIntervalMustBeATimeSpan(): void
    {
        $this->expectException(InvalidConfigurationException::class);

        $this->process(['verify_limit' => ['interval' => 'soon']]);
    }
}
