<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorOwnerType;
use VanDerSangen\ProjectTemplateBundle\Auth\Exception\NoTwoFactorMethodAvailableException;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\EmailTwoFactorCodeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorChallengeService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorLoginService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorPolicyService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSetupService;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorSubjectService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorUserTypeResolverInterface;

/**
 * A user type that requires two-factor and allows only the method by mail, for an account without an address: the
 * login cannot offer a method to set up, so it refuses with an exception instead of a setup step with no methods.
 */
class RequiredTwoFactorWithoutMethodTest extends KernelTestCase
{
    public function testARequiredSetupWithoutAMethodToOfferIsRefused(): void
    {
        self::bootKernel();
        $container = static::getContainer();
        $setupService = $this->createMock(TwoFactorSetupService::class);
        $setupService->method('findConfirmedSettingOf')->willReturn(null);
        $resolver = new class implements TwoFactorUserTypeResolverInterface {
            public function resolveUserTypeOf(TwoFactorSubject $subject): string
            {
                return 'mailmember';
            }
        };
        $policyService = new TwoFactorPolicyService(
            $resolver,
            ['mailmember' => ['mode' => 'required', 'methods' => ['email']]],
            ['totp', 'email'],
            $container->getParameter('project_template.two_factor.email_code'),
        );
        $loginService = new TwoFactorLoginService(
            $policyService,
            $setupService,
            $container->get(TwoFactorChallengeService::class),
            $container->get(TwoFactorSubjectService::class),
            $container->get(EmailTwoFactorCodeService::class),
        );

        $this->expectException(NoTwoFactorMethodAvailableException::class);

        $loginService->startAfterPassword($this->subjectWithoutAddress());
    }

    private function subjectWithoutAddress(): TwoFactorSubject
    {
        return new readonly class implements TwoFactorSubject {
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
                return null;
            }

            public function getTwoFactorAccountName(): string
            {
                return 'no-address';
            }
        };
    }
}
