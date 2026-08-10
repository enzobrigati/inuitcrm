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

namespace App\Tests\Http;

use App\Infrastructure\Persistence\Entity\User;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * Vérifie le verrouillage global : hors page de connexion, tout exige un compte.
 *
 * Isolation par transaction annulée — le compte créé ici ne survit pas au test.
 */
final class HomeControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private EntityManagerInterface $entityManager;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->entityManager = static::getContainer()->get(EntityManagerInterface::class);
        $this->entityManager->getConnection()->beginTransaction();
    }

    protected function tearDown(): void
    {
        $connection = $this->entityManager->getConnection();
        if ($connection->isTransactionActive()) {
            $connection->rollBack();
        }

        parent::tearDown();
    }

    public function testAnonymousIsRedirectedToLogin(): void
    {
        $this->client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    public function testLoginPageIsReachableWithoutAccount(): void
    {
        $this->client->request('GET', '/login');

        self::assertResponseIsSuccessful();
    }

    public function testAuthenticatedUserReachesHome(): void
    {
        $this->client->loginUser($this->persistedUser());
        $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
    }

    /**
     * Un compte désactivé n'est pas seulement privé de connexion : sa session existante cesse
     * d'être valide, le `UserChecker` étant consulté au rechargement de l'utilisateur.
     */
    public function testDeactivatedUserIsRejected(): void
    {
        $user = $this->persistedUser();
        $this->client->loginUser($user);

        $user->setActive(false);
        $this->entityManager->flush();

        $this->client->request('GET', '/');

        self::assertResponseRedirects('/login');
    }

    private function persistedUser(): User
    {
        $user = new User('test@example.test', 'Test', 'Compte');
        $user->setPassword('irrelevant-hash');

        $this->entityManager->persist($user);
        $this->entityManager->flush();

        return $user;
    }
}
