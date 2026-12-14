<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Unit\Shared;

use PHPUnit\Framework\TestCase;
use VanDerSangen\ProjectTemplateBundle\Shared\Service\CredentialEncryptor;

class CredentialEncryptorTest extends TestCase
{
    public function testKeyedHashIsStableForSameValueAndContext(): void
    {
        $first = (new CredentialEncryptor('test-secret'))->keyedHash('123456', 'two_factor_code');
        $second = (new CredentialEncryptor('test-secret'))->keyedHash('123456', 'two_factor_code');

        $this->assertSame($first, $second);
        $this->assertSame(64, strlen($first));
        $this->assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $first);
    }

    public function testKeyedHashDiffersPerContext(): void
    {
        $encryptor = new CredentialEncryptor('test-secret');

        $this->assertNotSame(
            $encryptor->keyedHash('123456', 'two_factor_code'),
            $encryptor->keyedHash('123456', 'other')
        );
    }

    public function testKeyedHashDiffersPerSecret(): void
    {
        $this->assertNotSame(
            (new CredentialEncryptor('secret-one'))->keyedHash('123456', 'two_factor_code'),
            (new CredentialEncryptor('secret-two'))->keyedHash('123456', 'two_factor_code')
        );
    }
}
