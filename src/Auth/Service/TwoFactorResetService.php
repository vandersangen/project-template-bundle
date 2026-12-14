<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorUserSettingRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;

/**
 * Switches two-factor authentication off for an account without asking for a code: for an administrator who resets
 * an account that lost its second factor, and for a disable that was already checked.
 */
readonly class TwoFactorResetService
{
    /**
     * @param TwoFactorUserSettingRepository $settingRepository The settings.
     * @param TwoFactorCodeRepository        $codeRepository    The codes sent by mail.
     */
    public function __construct(
        private TwoFactorUserSettingRepository $settingRepository,
        private TwoFactorCodeRepository $codeRepository,
    ) {
    }

    /**
     * Removes the setting of the account, confirmed or not, with its backup codes, and every code sent to it.
     *
     * @param TwoFactorSubject $subject The account.
     */
    public function resetTwoFactorOf(TwoFactorSubject $subject): void
    {
        $setting = $this->settingRepository->findSettingOf($subject);

        if ($setting !== null) {
            $this->settingRepository->remove($setting);
        }

        $this->codeRepository->removeAllCodesOf($subject);
    }
}
