<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use OTPHP\TOTP;
use PHPUnit\Framework\TestCase;
use ReflectionMethod;
use Symfony\Component\Clock\MockClock;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TotpService;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

class TotpServiceTest extends TestCase
{
    private function service(): TotpService
    {
        return new TotpService(new CredentialEncryptor('test-secret'));
    }

    public function testGenerateSecretIsNonEmptyBase32(): void
    {
        $secret = $this->service()->generateSecret();

        $this->assertNotEmpty($secret);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]+$/', $secret);
    }

    public function testProvisioningUriContainsIssuerAndAccount(): void
    {
        $service = $this->service();
        $secret = $service->generateSecret();

        $uri = $service->buildProvisioningUri($secret, 'user@qonnecthub.nl', 'Qonnecthub');

        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('Qonnecthub', $uri);
        $this->assertStringContainsString(rawurlencode('user@qonnecthub.nl'), $uri);
    }

    /**
     * The method verifyCode() existed in 0.9 but does not claim a code, so a code checked with it can be used again;
     * it stays for projects that call it, marked deprecated with the way to go instead.
     */
    public function testVerifyCodeIsDeprecatedInFavourOfClaimingTheTimeStep(): void
    {
        $docComment = (string) (new ReflectionMethod(TotpService::class, 'verifyCode'))->getDocComment();

        $this->assertMatchesRegularExpression('/@deprecated .*findTimeStepOfCode\(\)/s', $docComment);
        $this->assertStringContainsString('claimTotpTimeStepOnce()', $docComment);
    }

    public function testVerifyAcceptsCurrentCode(): void
    {
        $service = $this->service();
        $secret = $service->generateSecret();

        $code = TOTP::createFromSecret($secret)->now();

        $this->assertTrue($service->verifyCode($secret, $code));
    }

    public function testVerifyToleratesAdjacentWindowDrift(): void
    {
        $service = $this->service();
        $secret = $service->generateSecret();
        $totp = TOTP::createFromSecret($secret);

        // A code from the previous period must still validate (slow typing / drift).
        $previousCode = $totp->at(time() - $totp->getPeriod());

        $this->assertTrue($service->verifyCode($secret, $previousCode));
    }

    public function testFindTimeStepOfCodeGivesTheStepOfTheCurrentPreviousOrNextPeriod(): void
    {
        $clock = new MockClock('2026-12-13 10:00:10');
        $service = new TotpService(new CredentialEncryptor('test-secret'), $clock);
        $secret = $service->generateSecret();
        $totp = TOTP::createFromSecret($secret);
        $now = $clock->now()->getTimestamp();
        $currentStep = intdiv($now, 30);

        $this->assertSame($currentStep, $service->findTimeStepOfCode($secret, $totp->at($now)));
        $this->assertSame($currentStep - 1, $service->findTimeStepOfCode($secret, $totp->at($now - 30)));
        $this->assertSame($currentStep + 1, $service->findTimeStepOfCode($secret, $totp->at($now + 30)));
        $this->assertNull($service->findTimeStepOfCode($secret, $totp->at($now - 60)));
        $this->assertNull($service->findTimeStepOfCode($secret, ''));
    }

    public function testVerifyRejectsWrongCode(): void
    {
        $service = $this->service();
        $secret = $service->generateSecret();

        $this->assertFalse($service->verifyCode($secret, '000000'));
    }

    public function testVerifyIgnoresSurroundingWhitespace(): void
    {
        $service = $this->service();
        $secret = $service->generateSecret();
        $code = TOTP::createFromSecret($secret)->now();

        $this->assertTrue($service->verifyCode($secret, ' ' . substr($code, 0, 3) . ' ' . substr($code, 3) . ' '));
    }

    public function testSecretEncryptDecryptRoundtrip(): void
    {
        $service = $this->service();
        $secret = $service->generateSecret();

        $ciphertext = $service->encryptSecret($secret);

        $this->assertNotSame($secret, $ciphertext);
        $this->assertSame($secret, $service->decryptSecret($ciphertext));
    }
}
