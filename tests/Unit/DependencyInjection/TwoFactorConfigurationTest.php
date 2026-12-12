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
            ],
            $config['email_code'],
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
}
