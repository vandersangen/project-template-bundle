<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Tests\Functional\Auth;

use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorCode;
use VanDerSangen\ProjectTemplateBundle\Auth\Entity\TwoFactorMethod;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorMethodType;
use VanDerSangen\ProjectTemplateBundle\Auth\Enum\TwoFactorPurpose;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorCodeRepository;
use VanDerSangen\ProjectTemplateBundle\Auth\Repository\TwoFactorMethodRepository;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\User\Entity\User;

class TwoFactorRepositoryTest extends KernelTestCase
{
    private EntityManagerInterface $entityManager;
    private Connection $connection;
    private TwoFactorMethodRepository $methodRepository;
    private TwoFactorCodeRepository $codeRepository;

    /**
     * @var list<int>
     */
    private array $userIds = [];

    /**
     * @var list<int>
     */
    private array $superAdminUserIds = [];

    protected function setUp(): void
    {
        self::bootKernel();
        $container = static::getContainer();

        $this->entityManager = $container->get(EntityManagerInterface::class);
        $this->connection = $this->entityManager->getConnection();
        $this->methodRepository = $container->get(TwoFactorMethodRepository::class);
        $this->codeRepository = $container->get(TwoFactorCodeRepository::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->userIds as $userId) {
            $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$userId]);
        }

        foreach ($this->superAdminUserIds as $superAdminUserId) {
            $this->connection->executeStatement('DELETE FROM super_admin_users WHERE id = ?', [$superAdminUserId]);
        }

        parent::tearDown();
    }

    public function testMethodOfUserIsFoundAndCascadesOnUserDelete(): void
    {
        $user = $this->createUser();
        $method = new TwoFactorMethod($user, TwoFactorMethodType::TOTP);
        $method->setTotpSecret('encrypted-secret');
        $method->confirm(['hash-1', 'hash-2']);
        $this->methodRepository->save($method);
        $this->entityManager->clear();

        $found = $this->methodRepository->findMethodOf($user);

        $this->assertNotNull($found);
        $this->assertSame(TwoFactorMethodType::TOTP, $found->getMethod());
        $this->assertTrue($found->isConfirmed());
        $this->assertSame('encrypted-secret', $found->getTotpSecret());
        $this->assertSame(['hash-1', 'hash-2'], $found->getBackupCodes());

        $this->connection->executeStatement('DELETE FROM users WHERE id = ?', [$user->getId()]);

        $remaining = $this->connection->fetchOne(
            'SELECT COUNT(1) FROM two_factor_methods WHERE user_id = ?',
            [$user->getId()],
        );

        $this->assertSame(0, (int) $remaining);
    }

    public function testMethodOfSuperAdminIsSeparateFromUserWithSameId(): void
    {
        $sharedId = 1 + (int) $this->connection->fetchOne(
            'SELECT GREATEST(
                (SELECT COALESCE(MAX(id), 0) FROM users),
                (SELECT COALESCE(MAX(id), 0) FROM super_admin_users)
            )'
        );

        $this->connection->insert('users', [
            'id' => $sharedId,
            'email' => sprintf('same-id-%s@example.com', uniqid()),
            'password' => 'hash',
            'first_name' => 'Same',
            'last_name' => 'Id',
            'created_at' => '2026-12-12 10:00:00',
        ]);
        $this->userIds[] = $sharedId;

        $this->connection->insert('super_admin_users', [
            'id' => $sharedId,
            'username' => sprintf('same-id-%s', uniqid()),
            'password' => 'hash',
            'created_at' => '2026-12-12 10:00:00',
        ]);
        $this->superAdminUserIds[] = $sharedId;

        $user = $this->entityManager->find(User::class, $sharedId);
        $superAdminUser = $this->entityManager->find(SuperAdminUser::class, $sharedId);
        $this->assertNotNull($user);
        $this->assertNotNull($superAdminUser);

        $this->methodRepository->save(new TwoFactorMethod($user, TwoFactorMethodType::TOTP));
        $this->methodRepository->save(new TwoFactorMethod($superAdminUser, TwoFactorMethodType::EMAIL));
        $this->entityManager->clear();

        $methodOfUser = $this->methodRepository->findMethodOf($user);
        $methodOfSuperAdminUser = $this->methodRepository->findMethodOf($superAdminUser);

        $this->assertNotNull($methodOfUser);
        $this->assertNotNull($methodOfSuperAdminUser);
        $this->assertNotSame($methodOfUser->getId(), $methodOfSuperAdminUser->getId());
        $this->assertSame(TwoFactorMethodType::TOTP, $methodOfUser->getMethod());
        $this->assertSame(TwoFactorMethodType::EMAIL, $methodOfSuperAdminUser->getMethod());
    }

    public function testCountCodesOfSinceCountsOnlyThatOwnerAndWindow(): void
    {
        $subjectA = $this->createUser();
        $subjectB = $this->createUser();
        $now = new DateTimeImmutable();

        $this->codeRepository->save($this->code($subjectA, $now));
        $this->codeRepository->save($this->code($subjectA, $now->modify('-10 minutes')));
        $this->codeRepository->save($this->code($subjectA, $now->modify('-2 hours')));
        $this->codeRepository->save($this->code($subjectB, $now));

        $this->assertSame(2, $this->codeRepository->countCodesOfSince($subjectA, $now->modify('-1 hour')));
    }

    public function testLatestCodeOfIsTheNewestOfThatPurpose(): void
    {
        $user = $this->createUser();
        $now = new DateTimeImmutable();

        $older = $this->code($user, $now->modify('-5 minutes'));
        $newer = $this->code($user, $now->modify('-1 minute'));
        $setup = new TwoFactorCode(
            $user,
            TwoFactorPurpose::SETUP,
            str_repeat('b', 64),
            $now,
            $now->modify('+10 minutes'),
        );
        $this->codeRepository->save($older);
        $this->codeRepository->save($newer);
        $this->codeRepository->save($setup);

        $latestLoginCode = $this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::LOGIN);
        $latestSetupCode = $this->codeRepository->findLatestCodeOf($user, TwoFactorPurpose::SETUP);

        $this->assertSame($newer->getId(), $latestLoginCode?->getId());
        $this->assertSame($setup->getId(), $latestSetupCode?->getId());
    }

    public function testRemoveCodesOfOlderThanAndRemoveAllCodesOf(): void
    {
        $user = $this->createUser();
        $other = $this->createUser();
        $now = new DateTimeImmutable();

        $this->codeRepository->save($this->code($user, $now));
        $this->codeRepository->save($this->code($user, $now->modify('-2 days')));
        $this->codeRepository->save($this->code($other, $now->modify('-2 days')));

        $this->codeRepository->removeCodesOfOlderThan($user, $now->modify('-1 day'));

        $this->assertSame(1, $this->codeRepository->countCodesOfSince($user, $now->modify('-1 year')));
        $this->assertSame(1, $this->codeRepository->countCodesOfSince($other, $now->modify('-1 year')));

        $this->codeRepository->removeAllCodesOf($user);

        $this->assertSame(0, $this->codeRepository->countCodesOfSince($user, $now->modify('-1 year')));
        $this->assertSame(1, $this->codeRepository->countCodesOfSince($other, $now->modify('-1 year')));
    }

    public function testRemoveMethodDeletesIt(): void
    {
        $user = $this->createUser();
        $method = new TwoFactorMethod($user, TwoFactorMethodType::EMAIL);
        $this->methodRepository->save($method);

        $this->methodRepository->remove($method);

        $this->assertNull($this->methodRepository->findMethodOf($user));
    }

    private function createUser(): User
    {
        $user = new User();
        $user->setEmail(sprintf('two-factor-repository-%s@example.com', uniqid('', true)));
        $user->setPassword('hash');
        $user->setFirstName('Two');
        $user->setLastName('Factor');

        $this->entityManager->persist($user);
        $this->entityManager->flush();
        $this->userIds[] = (int) $user->getId();

        return $user;
    }

    /**
     * @param User              $user      The owner.
     * @param DateTimeImmutable $createdAt When the code was made.
     */
    private function code(User $user, DateTimeImmutable $createdAt): TwoFactorCode
    {
        return new TwoFactorCode(
            $user,
            TwoFactorPurpose::LOGIN,
            str_repeat('a', 64),
            $createdAt,
            $createdAt->modify('+10 minutes'),
        );
    }
}
