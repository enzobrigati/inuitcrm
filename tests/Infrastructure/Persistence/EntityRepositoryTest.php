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
use App\Domain\Record;
use App\Infrastructure\Persistence\EntityRepository;
use App\Infrastructure\Persistence\Schema\SchemaRebuilder;
use DateTimeImmutable;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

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
        self::assertNull($record->ownerId());   // aucun acteur courant branché
        self::assertNull($record->createdById);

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

    /** `owner_id` porte une FK vers `users` : il faut un compte réel (ADR n°13). */
    private function existingUserId(): int
    {
        $id = $this->connection->fetchOne(
            "INSERT INTO users (email, roles, password, first_name, last_name)
             VALUES ('owner@example.test', '[]', 'x', 'A', 'B') RETURNING id",
        );
        self::assertIsNumeric($id);

        return (int) $id;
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
