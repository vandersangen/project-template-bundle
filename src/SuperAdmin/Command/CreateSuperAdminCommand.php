<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\SuperAdmin\Command;

use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Entity\SuperAdminUser;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Repository\SuperAdminUserRepository;

#[AsCommand(
    name: 'bundle:super-admin:create',
    description: 'Maak een nieuwe super-admin gebruiker aan',
)]
class CreateSuperAdminCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly SuperAdminUserRepository $repository,
        private readonly UserPasswordHasherInterface $passwordHasher,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $io->title('Super-Admin aanmaken');

        $email = $io->ask('E-mailadres', null, $this->validEmail(...));

        if ($this->repository->findByEmail($email) !== null) {
            $io->error(sprintf('Er bestaat al een super-admin met e-mailadres "%s".', $email));

            return Command::FAILURE;
        }

        $plainPassword = $io->askHidden('Wachtwoord', function (?string $value): string {
            if (empty($value)) {
                throw new RuntimeException('Wachtwoord mag niet leeg zijn.');
            }
            if (strlen($value) < 12) {
                throw new RuntimeException('Wachtwoord moet minimaal 12 tekens bevatten.');
            }
            return $value;
        });

        $confirmation = $io->askHidden('Bevestig wachtwoord', function (?string $value): string {
            if (empty($value)) {
                throw new RuntimeException('Bevestiging mag niet leeg zijn.');
            }
            return $value;
        });

        if ($plainPassword !== $confirmation) {
            $io->error('Wachtwoorden komen niet overeen.');
            return Command::FAILURE;
        }

        $user = new SuperAdminUser();
        $user->setEmail($email);
        $user->setPassword($this->passwordHasher->hashPassword($user, $plainPassword));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(sprintf('Super-admin "%s" is succesvol aangemaakt.', $email));

        return Command::SUCCESS;
    }

    /**
     * @param string|null $value The answer.
     *
     * @return string The address without surrounding spaces.
     *
     * @throws RuntimeException When the answer is not a valid email address; the question is then asked again.
     */
    private function validEmail(?string $value): string
    {
        $email = trim((string) $value);

        if (filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException(sprintf('"%s" is geen geldig e-mailadres.', $email));
        }

        return $email;
    }
}
