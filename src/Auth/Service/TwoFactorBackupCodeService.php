<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Service;

use SensitiveParameter;
use Symfony\Component\Clock\ClockInterface;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorBackupCode;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorUserSetting;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorBackupCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

/**
 * Makes and checks the one-time backup codes of a two-factor setting.
 *
 * A backup code is shown once, as `xxxxx-xxxxx` (10 hexadecimal characters), and stored only as a keyed hash
 * (CredentialEncryptor::keyedHash(), context two_factor_backup_code). Checking one is a lookup on that hash, and using
 * it a conditional update, so neither costs a password hash nor leaves a change on an entity.
 */
final readonly class TwoFactorBackupCodeService
{
    private const string HASH_CONTEXT = 'two_factor_backup_code';
    private const int BACKUP_CODE_COUNT = 8;
    private const int BACKUP_CODE_BYTES = 5;

    /**
     * @param TwoFactorBackupCodeRepository $backupCodeRepository The stored backup codes.
     * @param CredentialEncryptor           $credentialEncryptor  Makes the keyed hash of a code.
     * @param ClockInterface                $clock                The current time.
     */
    public function __construct(
        private TwoFactorBackupCodeRepository $backupCodeRepository,
        private CredentialEncryptor $credentialEncryptor,
        private ClockInterface $clock,
    ) {
    }

    /**
     * Replaces every backup code of the setting, used or not, with eight new ones. Call it inside a transaction, so
     * the old codes are not gone without the new ones stored.
     *
     * @param TwoFactorUserSetting $setting The stored setting.
     *
     * @return list<string> The new codes in plain text, to be shown once; only their hashes are stored.
     */
    public function replaceBackupCodesOf(TwoFactorUserSetting $setting): array
    {
        $now = $this->clock->now();
        $plainCodes = [];
        $backupCodes = [];

        for ($index = 0; $index < self::BACKUP_CODE_COUNT; $index++) {
            $rawCode = bin2hex(random_bytes(self::BACKUP_CODE_BYTES));
            $plainCodes[] = sprintf('%s-%s', substr($rawCode, 0, 5), substr($rawCode, 5, 5));
            $backupCodes[] = new TwoFactorBackupCode($setting, $this->hashOf($rawCode), $now);
        }

        $this->backupCodeRepository->removeAllBackupCodesOf($setting);
        $this->backupCodeRepository->saveAll($backupCodes);

        return $plainCodes;
    }

    /**
     * Uses an unused backup code of the setting. Case, spaces and dashes in the input are ignored.
     *
     * @param TwoFactorUserSetting $setting The confirmed setting.
     * @param string               $code    The code as typed.
     *
     * @return bool Whether the code was a backup code of the setting that was not used yet; it is used now.
     */
    public function useBackupCode(TwoFactorUserSetting $setting, #[SensitiveParameter] string $code): bool
    {
        $normalisedCode = strtolower(preg_replace('/[^a-zA-Z0-9]/', '', $code) ?? '');

        if ($normalisedCode === '') {
            return false;
        }

        $backupCodeId = $this->backupCodeRepository->findBackupCodeIdByHash($setting, $this->hashOf($normalisedCode));

        if ($backupCodeId === null) {
            return false;
        }

        return $this->backupCodeRepository->markUsedOnce($backupCodeId, $this->clock->now());
    }

    /**
     * @param string $normalisedCode The code in lower case, without separators.
     *
     * @return string The keyed hash of the code.
     */
    private function hashOf(#[SensitiveParameter] string $normalisedCode): string
    {
        return $this->credentialEncryptor->keyedHash($normalisedCode, self::HASH_CONTEXT);
    }
}
