<?php

declare(strict_types=1);

namespace VanDerSangen\ProjectTemplateBundle\Auth\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use VanDerSangen\ProjectTemplateBundle\Auth\Service\TwoFactorResetService;
use VanDerSangen\ProjectTemplateBundle\Auth\TwoFactorSubject;
use VanDerSangen\ProjectTemplateBundle\SuperAdmin\Repository\SuperAdminUserRepository;
use VanDerSangen\ProjectTemplateBundle\User\Service\UserService;

/**
 * Switches two-factor authentication off for an account that lost its second factor.
 */
#[AsCommand(
    name: 'bundle:two-factor:reset',
    description: 'Zet tweestapsverificatie uit voor een gebruiker (e-mailadres) of super-admin (e-mailadres)',
)]
class ResetTwoFactorCommand extends Command
{
    private const string OWNER_USER = 'user';
    private const string OWNER_SUPER_ADMIN = 'super-admin';

    /**
     * @param UserService              $userService              Finds users by mail address.
     * @param SuperAdminUserRepository $superAdminUserRepository Finds super admins by email address.
     * @param TwoFactorResetService    $resetService             Removes the method and the codes.
     */
    public function __construct(
        private readonly UserService $userService,
        private readonly SuperAdminUserRepository $superAdminUserRepository,
        private readonly TwoFactorResetService $resetService,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('owner', InputArgument::REQUIRED, 'user of super-admin')
            ->addArgument('identifier', InputArgument::REQUIRED, 'E-mailadres van de gebruiker of super-admin');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $owner = (string) $input->getArgument('owner');
        $identifier = (string) $input->getArgument('identifier');

        if ($owner !== self::OWNER_USER && $owner !== self::OWNER_SUPER_ADMIN) {
            $io->error('Het eerste argument is "user" of "super-admin".');

            return Command::FAILURE;
        }

        $subject = $this->findSubject($owner, $identifier);

        if ($subject === null) {
            $io->error(sprintf(
                'Geen %s gevonden met %s.',
                $owner === self::OWNER_USER ? 'gebruiker' : 'super-admin',
                $identifier,
            ));

            return Command::FAILURE;
        }

        $this->resetService->resetTwoFactorOf($subject);
        $io->success(sprintf('Tweestapsverificatie van %s is uitgezet.', $identifier));

        return Command::SUCCESS;
    }

    /**
     * @param string $owner      Either user or super-admin.
     * @param string $identifier The email address of the user or the super admin.
     */
    private function findSubject(string $owner, string $identifier): ?TwoFactorSubject
    {
        return $owner === self::OWNER_USER
            ? $this->userService->findByEmail($identifier)
            : $this->superAdminUserRepository->findByEmail($identifier);
    }
}
