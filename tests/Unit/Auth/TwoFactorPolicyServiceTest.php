<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Auth;

use PHPUnit\Framework\TestCase;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMode;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\UnknownTwoFactorUserTypeException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\DefaultTwoFactorUserTypeResolver;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorPolicyService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;

class TwoFactorPolicyServiceTest extends TestCase
{
    private const EMAIL_CODE = [
        'length' => 6,
        'valid_minutes' => 10,
        'max_attempts' => 5,
        'resend_after_seconds' => 60,
        'max_per_hour' => 5,
    ];

    private function subject(): TwoFactorSubject
    {
        return new class implements TwoFactorSubject {
            public function getId(): ?int
            {
                return 1;
            }

            public function getTwoFactorOwnerType(): TwoFactorOwnerType
            {
                return TwoFactorOwnerType::USER;
            }

            public function getTwoFactorEmail(): ?string
            {
                return 'a@example.com';
            }

            public function getTwoFactorAccountName(): string
            {
                return 'a@example.com';
            }
        };
    }

    private function resolverReturning(string $type): TwoFactorUserTypeResolverInterface
    {
        return new readonly class ($type) implements TwoFactorUserTypeResolverInterface {
            public function __construct(private string $type)
            {
            }

            public function resolveUserTypeOf(TwoFactorSubject $subject): string
            {
                return $this->type;
            }
        };
    }

    public function testDefaultConfigIsOptionalForEveryone(): void
    {
        $service = new TwoFactorPolicyService(
            new DefaultTwoFactorUserTypeResolver(),
            ['default' => ['mode' => 'optional']],
            self::EMAIL_CODE,
        );

        $this->assertSame(TwoFactorMode::OPTIONAL, $service->modeFor($this->subject()));
    }

    public function testModeComesFromResolvedType(): void
    {
        $types = ['member' => ['mode' => 'required'], 'admin' => ['mode' => 'optional']];

        $member = new TwoFactorPolicyService($this->resolverReturning('member'), $types, self::EMAIL_CODE);
        $admin = new TwoFactorPolicyService($this->resolverReturning('admin'), $types, self::EMAIL_CODE);

        $this->assertSame(TwoFactorMode::REQUIRED, $member->modeFor($this->subject()));
        $this->assertSame(TwoFactorMode::OPTIONAL, $admin->modeFor($this->subject()));
    }

    public function testUnknownTypeThrows(): void
    {
        $service = new TwoFactorPolicyService(
            $this->resolverReturning('ghost'),
            ['default' => ['mode' => 'off']],
            self::EMAIL_CODE,
        );

        $this->expectException(UnknownTwoFactorUserTypeException::class);

        $service->modeFor($this->subject());
    }

    public function testEmailCodeSettingsAreReturned(): void
    {
        $service = new TwoFactorPolicyService(
            new DefaultTwoFactorUserTypeResolver(),
            ['default' => ['mode' => 'optional']],
            self::EMAIL_CODE,
        );

        $this->assertSame(self::EMAIL_CODE, $service->emailCodeSettings());
    }
}
