<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Switches two-factor authentication off for an account without asking for a code: for an administrator who resets
 * an account that lost its second factor, and for a disable that was already checked.
 */
readonly class TwoFactorResetService
{
    /**
     * @param TwoFactorMethodRepository $methodRepository The methods.
     * @param TwoFactorCodeRepository   $codeRepository   The codes sent by mail.
     */
    public function __construct(
        private TwoFactorMethodRepository $methodRepository,
        private TwoFactorCodeRepository $codeRepository,
    ) {
    }

    /**
     * Removes the method of the account, confirmed or not, and every code sent to it.
     *
     * @param TwoFactorSubject $subject The account.
     */
    public function resetTwoFactorOf(TwoFactorSubject $subject): void
    {
        $method = $this->methodRepository->findMethodOf($subject);

        if ($method !== null) {
            $this->methodRepository->remove($method);
        }

        $this->codeRepository->removeAllCodesOf($subject);
    }
}
