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

use App\Domain\Record;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Persistence\EntityRepository;
use App\Infrastructure\Persistence\Schema\SchemaRebuilder;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * L'écran de liste de bout en bout : une entité définie par métadonnées, une table créée par le
 * rebuild, des enregistrements écrits par le repository, et le HTML qui en sort.
 *
 * C'est la première traversée complète de la stack — celle qui doit permettre de juger l'ADR n°1.
 */
final class EntityListControllerTest extends WebTestCase
{
    private KernelBrowser $client;
    private Connection $connection;
    private EntityRepository $repository;

    protected function setUp(): void
    {
        $this->client = static::createClient();

        // Sans ça, le client redémarre le kernel à chaque requête et ouvre une *nouvelle*
        // connexion : la table créée par le rebuild et le compte connecté, tous deux dans une
        // transaction non validée, deviendraient invisibles — le second appel repartirait en 302
        // vers /login. Nécessaire dès qu'un test enchaîne deux requêtes (suivre un lien).
        $this->client->disableReboot();

        $container = static::getContainer();

        $this->connection = $container->get(EntityManagerInterface::class)->getConnection();
        $this->repository = $container->get(EntityRepository::class);

        $this->connection->executeStatement('DROP TABLE IF EXISTS e_visite');
        $this->connection->beginTransaction();

        // Table réelle produite par le rebuild : rien n'est monté à la main pour le test.
        $rebuilder = $container->get(SchemaRebuilder::class);
        $rebuilder->apply($rebuilder->plan());

        $user = new User('liste@example.test', 'Test', 'Liste');
        $user->setPassword('irrelevant-hash');
        $container->get(EntityManagerInterface::class)->persist($user);
        $container->get(EntityManagerInterface::class)->flush();

        $this->client->loginUser($user);
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testColumnsAndValuesComeFromMetadata(): void
    {
        $this->seed(['fr', 'en']);

        $crawler = $this->client->request('GET', '/e/visite');

        self::assertResponseIsSuccessful();

        // Les en-têtes sont les champs déclarés, dans l'ordre de la définition, et affichés sous
        // leur libellé traduit — jamais sous leur nom technique (ADR n°24).
        self::assertSame(
            ['Date', 'Capacité', 'Langue', 'Tarif'],
            $crawler->filter('thead th')->each(static fn ($th): string => trim($th->text())),
        );

        self::assertCount(2, $crawler->filter('tbody tr'));
        self::assertStringContainsString('01/03/2026', $crawler->filter('tbody tr')->first()->text()); // date formatée
        self::assertStringContainsString('15,00 €', $crawler->filter('tbody tr')->first()->text());    // money : centimes → euros
    }

    public function testEmptyEntityShowsAPlaceholderRatherThanAnEmptyTable(): void
    {
        $crawler = $this->client->request('GET', '/e/visite');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('Aucun enregistrement', $crawler->filter('tbody')->text());
    }

    public function testSortingIsDrivenByTheUrl(): void
    {
        $this->seed(['fr', 'en', 'de']);

        $crawler = $this->client->request('GET', '/e/visite?sort=langue&dir=desc');

        self::assertResponseIsSuccessful();
        // 3ᵉ colonne = `langue`, dans l'ordre de la définition.
        self::assertSame(
            ['fr', 'en', 'de'],
            $crawler->filter('tbody tr')->each(static fn ($tr): string => trim($tr->filter('td')->eq(2)->text())),
        );
    }

    /**
     * Requête HTMX : seul le tableau repart, pas la page. C'est ce qui permet de trier sans
     * recharger — et le même contrôleur sert les deux, donc l'écran marche sans JavaScript.
     */
    public function testHtmxRequestReturnsOnlyTheTableFragment(): void
    {
        $this->seed(['fr']);

        $this->client->request('GET', '/e/visite', server: ['HTTP_HX-Request' => 'true']);

        $html = (string) $this->client->getResponse()->getContent();

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('id="records"', $html);
        self::assertStringNotContainsString('<html', $html); // pas de layout
    }

    /** Les liens d'en-tête ne sont pas décoratifs : on en suit un et on vérifie qu'il trie vraiment. */
    public function testSortLinkIsFollowable(): void
    {
        $this->seed(['fr', 'en', 'de']);

        $crawler = $this->client->request('GET', '/e/visite');
        $langueLink = $crawler->filter('thead th a')->eq(2)->attr('href') ?? '';

        $sorted = $this->client->request('GET', $langueLink);

        self::assertResponseIsSuccessful();
        self::assertSame(
            ['de', 'en', 'fr'], // ordre croissant sur `langue`
            $sorted->filter('tbody tr')->each(static fn ($tr): string => trim($tr->filter('td')->eq(2)->text())),
        );
    }

    public function testUnknownEntityIsNotFound(): void
    {
        $this->client->request('GET', '/e/inexistante');

        self::assertResponseStatusCodeSame(404);
    }

    /** Une colonne de tri forgée dans l'URL est refusée avant d'atteindre le SQL. */
    public function testUnknownSortFieldIsRejected(): void
    {
        $this->client->request('GET', '/e/visite?sort=id;DROP+TABLE+e_visite');

        self::assertResponseStatusCodeSame(400);
    }

    public function testHomeListsAvailableEntities(): void
    {
        $crawler = $this->client->request('GET', '/');

        self::assertResponseIsSuccessful();
        self::assertCount(1, $crawler->filter('a[href="/e/visite"]'));
    }

    /**
     * @param list<string> $langues
     */
    private function seed(array $langues): void
    {
        $date = new DateTimeImmutable('2026-03-01');

        foreach ($langues as $index => $langue) {
            $this->repository->insert('visite', Record::new([
                'date' => $date->modify(\sprintf('+%d days', $index)),
                'capacite' => 10 + $index,
                'langue' => $langue,
                'tarif' => 1500,
            ]));
        }
    }
}
