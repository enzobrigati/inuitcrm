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

namespace App\Tests\Infrastructure\Persistence;

use App\Domain\Metadata\Exception\InvalidRecord;
use App\Domain\Metadata\Exception\UnknownEntity;
use App\Domain\Query\Direction;
use App\Domain\Query\Filter;
use App\Domain\Query\Operator;
use App\Domain\Query\RecordQuery;
use App\Domain\Query\Sort;
use App\Domain\Record;
use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Persistence\EntityRepository;
use App\Infrastructure\Persistence\Schema\SchemaRebuilder;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Security\Core\Authentication\Token\Storage\TokenStorageInterface;
use Symfony\Component\Security\Core\Authentication\Token\UsernamePasswordToken;

/**
 * Test d'intégration du chemin de lecture : une ligne écrite en base revient en Record typé.
 * Même isolation par transaction/rollback que le rebuild (base « app_test »).
 */
final class EntityRepositoryTest extends KernelTestCase
{
    private Connection $connection;
    private EntityRepository $repository;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->repository = $container->get(EntityRepository::class);

        $this->connection->executeStatement('DROP TABLE IF EXISTS e_visite');
        $this->connection->beginTransaction();

        // Table réelle via le rebuild lui-même — on reste de bout en bout piloté par métadonnées.
        $rebuilder = $container->get(SchemaRebuilder::class);
        $rebuilder->apply($rebuilder->plan());
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testFindReturnsTypedRecord(): void
    {
        $idRaw = $this->connection->fetchOne(
            "INSERT INTO e_visite (created_at, updated_at, date, capacite, langue, tarif)
             VALUES (NOW(), NOW(), '2026-07-01', 30, 'fr', 1500) RETURNING id",
        );
        self::assertIsNumeric($idRaw);
        $id = (int) $idRaw;

        $record = $this->repository->find('visite', $id);

        self::assertNotNull($record);
        self::assertSame($id, $record->id);
        self::assertSame('fr', $record->get('langue'));
        self::assertSame(30, $record->get('capacite'));   // integer → int
        self::assertSame(1500, $record->get('tarif'));     // money (bigint) → int

        $date = $record->get('date');
        self::assertInstanceOf(DateTimeImmutable::class, $date); // date → objet, pas string
        self::assertSame('2026-07-01', $date->format('Y-m-d'));
    }

    /**
     * Le sac de valeurs ne porte que du métier ; les attributs système ont leurs accesseurs
     * typés (ADR n°19). Un formulaire piloté par métadonnées peut donc afficher `values()`
     * sans filtrer, et la validation n'a aucune colonne système à écarter.
     */
    public function testHydrationSeparatesBusinessValuesFromSystemAttributes(): void
    {
        $idRaw = $this->connection->fetchOne(
            "INSERT INTO e_visite (created_at, updated_at, date, capacite, langue)
             VALUES (NOW(), NOW(), '2026-07-01', 10, 'en') RETURNING id",
        );
        self::assertIsNumeric($idRaw);
        $id = (int) $idRaw;

        $record = $this->repository->find('visite', $id);

        self::assertNotNull($record);
        self::assertSame($id, $record->id);
        self::assertSame(['date', 'capacite', 'langue', 'tarif'], array_keys($record->values()));

        self::assertFalse($record->has('id'));
        self::assertFalse($record->has('created_at'));
        self::assertFalse($record->has('owner_id'));

        self::assertInstanceOf(DateTimeImmutable::class, $record->createdAt);
        self::assertInstanceOf(DateTimeImmutable::class, $record->updatedAt);
        self::assertNull($record->ownerId());   // ligne écrite hors repository : ni responsable…
        self::assertNull($record->createdById); // …ni créateur

        self::assertTrue($record->has('tarif')); // nullable non renseigné : présent, à null
        self::assertNull($record->get('tarif'));
    }

    public function testAssignedOwnerIsPersistedAndReloaded(): void
    {
        $record = Record::new([
            'date' => new DateTimeImmutable('2026-09-01'),
            'capacite' => 12,
            'langue' => 'fr',
        ]);
        $record->assignOwner($this->existingUserId());

        $saved = $this->repository->insert('visite', $record);

        self::assertNotNull($saved->id);
        self::assertSame($record->ownerId(), $saved->ownerId());
        self::assertFalse($saved->ownerChanged()); // rechargé → propre
    }

    /**
     * Une réassignation seule doit écrire, alors qu'aucune valeur métier n'a changé.
     */
    public function testReassignmentAloneTriggersUpdate(): void
    {
        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-09-02'),
            'capacite' => 8,
            'langue' => 'de',
        ]));

        self::assertNull($saved->ownerId());
        $ownerId = $this->existingUserId();
        $saved->assignOwner($ownerId);

        self::assertSame([], $saved->changes()); // rien de métier
        self::assertTrue($saved->ownerChanged());

        $updated = $this->repository->update('visite', $saved);

        self::assertSame($ownerId, $updated->ownerId());
    }

    /** `owner_id` et `created_by_id` portent une FK vers `users` : il faut un compte réel (ADR n°13). */
    private function existingUserId(string $email = 'owner@example.test'): int
    {
        $id = $this->connection->fetchOne(
            'INSERT INTO users (email, roles, password, first_name, last_name)
             VALUES (?, \'[]\', \'x\', \'A\', \'B\') RETURNING id',
            [$email],
        );
        self::assertIsNumeric($id);

        return (int) $id;
    }

    /**
     * Pose un jeton de pare-feu hors requête HTTP — c'est ce que lit `CurrentActor`. On exerce
     * ainsi le vrai câblage (jeton → `Security` → identifiant) plutôt qu'un service substitué.
     */
    private function authenticateAs(int $userId): void
    {
        $container = self::getContainer();

        $user = $container->get(EntityManagerInterface::class)->find(User::class, $userId);
        self::assertInstanceOf(User::class, $user);

        $container->get(TokenStorageInterface::class)->setToken(new UsernamePasswordToken($user, 'main'));
    }

    public function testListReturnsEveryRecordWithItsTotal(): void
    {
        $this->seed(['fr', 'en', 'de']);

        $page = $this->repository->list('visite');

        self::assertCount(3, $page->records);
        self::assertSame(3, $page->total);
    }

    public function testListFiltersOnBusinessField(): void
    {
        $this->seed(['fr', 'en', 'fr']);

        $page = $this->repository->list('visite', new RecordQuery(
            filters: [new Filter('langue', Operator::Equals, 'fr')],
        ));

        self::assertCount(2, $page->records);
        self::assertSame(2, $page->total);
    }

    /** Les bornes d'une plage, sur une valeur typée (date) et non une chaîne. */
    public function testListFiltersOnDateRange(): void
    {
        $this->seed(['fr', 'en', 'de'], new DateTimeImmutable('2026-03-01'));

        $page = $this->repository->list('visite', new RecordQuery(
            filters: [new Filter('date', Operator::GreaterThanOrEqual, new DateTimeImmutable('2026-03-02'))],
        ));

        self::assertCount(2, $page->records); // les deux jours suivants
    }

    public function testListSortsAndPaginates(): void
    {
        $this->seed(['fr', 'en', 'de']);

        $page = $this->repository->list('visite', new RecordQuery(
            sort: [new Sort('langue', Direction::Desc)],
            limit: 2,
        ));

        self::assertSame(['fr', 'en'], array_map(static fn (Record $r): mixed => $r->get('langue'), $page->records));

        // Le total ignore la tranche : c'est lui qui permet d'afficher « page 1 sur 2 ».
        self::assertSame(3, $page->total);

        $second = $this->repository->list('visite', new RecordQuery(
            sort: [new Sort('langue', Direction::Desc)],
            limit: 2,
            offset: 2,
        ));

        self::assertSame(['de'], array_map(static fn (Record $r): mixed => $r->get('langue'), $second->records));
    }

    /**
     * Sans critère départageant les ex æquo, Postgres ne garantit aucun ordre : la pagination
     * pourrait rendre deux fois la même ligne. Le repli sur `id` rend le parcours déterministe.
     */
    public function testPaginationIsStableWhenSortValuesAreEqual(): void
    {
        $this->seed(['fr', 'fr', 'fr', 'fr']);

        $seen = [];
        for ($offset = 0; $offset < 4; $offset += 2) {
            $page = $this->repository->list('visite', new RecordQuery(
                sort: [new Sort('langue')],
                limit: 2,
                offset: $offset,
            ));

            foreach ($page->records as $record) {
                $seen[] = $record->id;
            }
        }

        self::assertCount(4, array_unique($seen)); // aucune ligne vue deux fois, aucune omise
    }

    /** La projection ne charge que ce qu'on demande — plus les colonnes système, sans quoi rien ne s'hydrate. */
    public function testListProjectsRequestedFieldsOnly(): void
    {
        $this->seed(['fr']);

        $page = $this->repository->list('visite', new RecordQuery(fields: ['langue']));

        $record = $page->records[0];
        self::assertSame(['langue'], array_keys($record->values()));
        self::assertFalse($record->has('capacite'));      // non chargé — pas « absent en base »
        self::assertInstanceOf(DateTimeImmutable::class, $record->createdAt); // système, toujours là
    }

    /**
     * @param list<string> $langues
     */
    private function seed(array $langues, ?DateTimeImmutable $from = null): void
    {
        $from ??= new DateTimeImmutable('2026-03-01');

        foreach ($langues as $index => $langue) {
            $this->repository->insert('visite', Record::new([
                'date' => $from->modify(\sprintf('+%d days', $index)),
                'capacite' => 10 + $index,
                'langue' => $langue,
            ]));
        }
    }

    public function testFindReturnsNullWhenAbsent(): void
    {
        self::assertNull($this->repository->find('visite', 999_999));
    }

    public function testFindThrowsOnUnknownEntity(): void
    {
        $this->expectException(UnknownEntity::class);

        $this->repository->find('inconnu', 1);
    }

    public function testInsertPersistsAndReturnsCompleteRecord(): void
    {
        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'capacite' => 25,
            'langue' => 'es',
            'tarif' => 3000,
        ]));

        self::assertNotNull($saved->id);
        self::assertSame('es', $saved->get('langue'));
        self::assertSame(25, $saved->get('capacite'));
        self::assertSame(3000, $saved->get('tarif'));

        self::assertInstanceOf(DateTimeImmutable::class, $saved->createdAt); // horodaté à l'insertion

        // Relecture indépendante → strictement identique (RETURNING * ≡ find).
        $reloaded = $this->repository->find('visite', $saved->id);
        self::assertNotNull($reloaded);
        self::assertEquals($saved->values(), $reloaded->values());
        self::assertEquals($saved->createdAt, $reloaded->createdAt);
    }

    public function testInsertStoresOmittedNullableAsNull(): void
    {
        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'capacite' => 10,
            'langue' => 'fr',
        ]));

        self::assertTrue($saved->has('tarif')); // présent dans le sac…
        self::assertNull($saved->get('tarif'));  // …à null (colonne nullable omise)
    }

    public function testInsertStampsCurrentActorAsCreator(): void
    {
        $userId = $this->existingUserId('createur@example.test');
        $this->authenticateAs($userId);

        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-10-01'),
            'capacite' => 15,
            'langue' => 'fr',
        ]));

        self::assertSame($userId, $saved->createdById);
    }

    /**
     * La distinction de l'ADR n°13 tenue par le code : `created_by_id` est de l'audit et vient de
     * l'acteur courant, `owner_id` est une assignation métier que le repository ne devine jamais.
     * Sans responsable, l'enregistrement reste invisible (ADR n°16) — le défaut « moi » est une
     * décision de la couche appelante, pas d'ici.
     */
    public function testInsertNeverAssignsOwnerFromCurrentActor(): void
    {
        $this->authenticateAs($this->existingUserId('createur@example.test'));

        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-10-02'),
            'capacite' => 15,
            'langue' => 'fr',
        ]));

        self::assertNotNull($saved->createdById);
        self::assertNull($saved->ownerId());
    }

    /** Le créateur est immuable : un autre compte qui modifie n'écrase pas l'audit de création. */
    public function testUpdateNeverRewritesCreator(): void
    {
        $creatorId = $this->existingUserId('createur@example.test');
        $this->authenticateAs($creatorId);

        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-10-03'),
            'capacite' => 15,
            'langue' => 'fr',
        ]));

        $this->authenticateAs($this->existingUserId('autre@example.test'));
        $saved->set('langue', 'it');
        $updated = $this->repository->update('visite', $saved);

        self::assertSame('it', $updated->get('langue'));
        self::assertSame($creatorId, $updated->createdById);
    }

    public function testInsertRejectsUnknownField(): void
    {
        $this->expectException(InvalidRecord::class);

        $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'capacite' => 10,
            'langue' => 'fr',
            'inconnu' => 'x',
        ]));
    }

    public function testInsertRejectsMissingRequiredField(): void
    {
        $this->expectException(InvalidRecord::class);

        // 'capacite' (NOT NULL) manquant → refusé avant l'INSERT.
        $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'langue' => 'fr',
        ]));
    }

    public function testInsertRejectsAlreadyPersisted(): void
    {
        $this->expectException(InvalidRecord::class);

        $this->repository->insert('visite', Record::persisted(1, ['langue' => 'fr']));
    }

    public function testUpdateWritesOnlyChangedColumns(): void
    {
        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'capacite' => 10,
            'langue' => 'fr',
        ]));

        // Un tiers modifie `capacite` directement en base (hors repository).
        $this->connection->executeStatement('UPDATE e_visite SET capacite = 999 WHERE id = ?', [$saved->id]);

        // On ne change que `langue` : l'update ne doit PAS réécrire `capacite`.
        $saved->set('langue', 'de');
        $updated = $this->repository->update('visite', $saved);

        self::assertSame('de', $updated->get('langue'));
        self::assertSame(999, $updated->get('capacite')); // preuve : `capacite` non réécrit
    }

    public function testUpdateWithoutChangesIsNoOp(): void
    {
        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'capacite' => 10,
            'langue' => 'fr',
        ]));

        self::assertSame($saved, $this->repository->update('visite', $saved)); // même instance, aucune écriture
    }

    public function testUpdateRejectsNotPersisted(): void
    {
        $this->expectException(InvalidRecord::class);

        $this->repository->update('visite', Record::new(['langue' => 'fr']));
    }

    public function testUpdateRejectsChangingUnknownField(): void
    {
        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'capacite' => 10,
            'langue' => 'fr',
        ]));
        $saved->set('inconnu', 'x');

        $this->expectException(InvalidRecord::class);

        $this->repository->update('visite', $saved);
    }

    public function testUpdateRejectsNullingRequiredField(): void
    {
        $saved = $this->repository->insert('visite', Record::new([
            'date' => new DateTimeImmutable('2026-08-15'),
            'capacite' => 10,
            'langue' => 'fr',
        ]));
        $saved->set('langue', null);

        $this->expectException(InvalidRecord::class);

        $this->repository->update('visite', $saved);
    }
}
