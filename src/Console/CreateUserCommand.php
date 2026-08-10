<?php

declare(strict_types=1);

/*
 * This file is part of the inuitcrm project.
 *
 * (c) Enzo Brigati <pro.enzobrg@gmail.com>
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace App\Console;

use App\Infrastructure\Persistence\Entity\Team;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Persistence\UserRepository;
use Doctrine\ORM\EntityManagerInterface;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

/**
 * Amorçage d'un compte de connexion — il n'existe pas d'écran d'administration (ADR n°17).
 *
 * Le mot de passe n'est jamais une option de ligne de commande : il fuirait dans l'historique
 * du shell et les journaux de CI. Saisi masqué, ou engendré aléatoirement en mode non interactif.
 */
#[AsCommand(
    name: 'crm:user:create',
    description: 'Crée un compte de connexion.',
)]
final class CreateUserCommand extends Command
{
    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        private readonly UserRepository $users,
        private readonly UserPasswordHasherInterface $hasher,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('email', InputArgument::REQUIRED, 'Adresse e-mail — sert d\'identifiant de connexion.')
            ->addArgument('first-name', InputArgument::REQUIRED, 'Prénom.')
            ->addArgument('last-name', InputArgument::REQUIRED, 'Nom.')
            ->addOption('admin', null, InputOption::VALUE_NONE, 'Accorde ROLE_ADMIN.')
            ->addOption('team', null, InputOption::VALUE_REQUIRED, 'Équipe de rattachement (créée si absente).');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $email = self::stringArgument($input, 'email');

        if (null !== $this->users->findOneBy(['email' => $email])) {
            $io->error(\sprintf('Un compte existe déjà pour « %s ».', $email));

            return Command::FAILURE;
        }

        $user = new User($email, self::stringArgument($input, 'first-name'), self::stringArgument($input, 'last-name'));

        if (true === $input->getOption('admin')) {
            $user->setRoles(['ROLE_ADMIN']);
        }

        $team = $this->resolveTeam($input, $io);
        if (null !== $team) {
            $user->addTeam($team);
        }

        [$plainPassword, $generated] = $this->resolvePassword($input, $io);
        $user->setPassword($this->hasher->hashPassword($user, $plainPassword));

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        $io->success(\sprintf('Compte « %s » créé.', $email));

        if ($generated) {
            $io->warning(\sprintf('Mot de passe engendré : %s — affiché une seule fois.', $plainPassword));
        }

        return Command::SUCCESS;
    }

    private function resolveTeam(InputInterface $input, SymfonyStyle $io): ?Team
    {
        $name = $input->getOption('team');
        if (!\is_string($name) || '' === $name) {
            return null;
        }

        $team = $this->entityManager->getRepository(Team::class)->findOneBy(['name' => $name]);
        if (null !== $team) {
            return $team;
        }

        $team = new Team($name);
        $this->entityManager->persist($team);
        $io->note(\sprintf('Équipe « %s » créée.', $name));

        return $team;
    }

    /**
     * @return array{string, bool} le mot de passe en clair, et s'il a été engendré
     */
    private function resolvePassword(InputInterface $input, SymfonyStyle $io): array
    {
        if (!$input->isInteractive()) {
            return [bin2hex(random_bytes(12)), true];
        }

        // Le validateur fait redemander la saisie au lieu d'échouer ; la vérification qui suit
        // n'est là que parce que `askHidden()` reste typé `mixed`.
        $answer = $io->askHidden('Mot de passe', static function (mixed $value): string {
            if (!\is_string($value) || '' === trim($value)) {
                throw new RuntimeException('Le mot de passe ne peut pas être vide.');
            }

            return $value;
        });

        if (!\is_string($answer)) {
            throw new RuntimeException('Saisie du mot de passe inexploitable.');
        }

        return [$answer, false];
    }

    private static function stringArgument(InputInterface $input, string $name): string
    {
        $value = $input->getArgument($name);

        return \is_string($value) ? $value : '';
    }
}
