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

namespace App\Tests\Infrastructure\Persistence\Schema;

use App\Infrastructure\Persistence\Schema\SchemaRebuilder;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * Test d'intégration : le rebuild parle à un vrai Postgres (base « app_test »).
 *
 * Isolation par transaction — le DDL Postgres est transactionnel, donc chaque test crée/modifie
 * ses tables puis annule tout au rollback : la base reste vierge d'un test à l'autre.
 */
final class SchemaRebuilderTest extends KernelTestCase
{
    private Connection $connection;
    private SchemaRebuilder $rebuilder;

    protected function setUp(): void
    {
        self::bootKernel();
        $container = self::getContainer();
        $this->connection = $container->get(Connection::class);
        $this->rebuilder = $container->get(SchemaRebuilder::class);

        // Déterminisme : repartir d'une base sans la table gérée, quoi qu'il se soit passé avant.
        $this->connection->executeStatement('DROP TABLE IF EXISTS e_visite');
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testPlanOnEmptySchemaCreatesManagedTable(): void
    {
        $plan = $this->rebuilder->plan();

        self::assertFalse($plan->isEmpty());
        self::assertFalse($plan->hasDestructive());
        self::assertStringContainsString('CREATE TABLE e_visite', implode("\n", $plan->statements));
    }

    public function testApplyIsIdempotent(): void
    {
        $this->rebuilder->apply($this->rebuilder->plan());

        // Le piège classique : les colonnes identity Postgres ne doivent pas re-diffuser.
        self::assertTrue($this->rebuilder->plan()->isEmpty());
    }

    public function testLeavesUnmanagedTablesUntouched(): void
    {
        // Une table hors périmètre (sans préfixe « e_ ») : le rebuild ne doit jamais la voir.
        $this->connection->executeStatement('CREATE TABLE tech_dummy (id INT)');

        $plan = $this->rebuilder->plan();

        self::assertFalse($plan->hasDestructive());
        self::assertStringNotContainsString('tech_dummy', implode("\n", $plan->statements));
    }

    public function testReportsDroppedColumnAsDestructive(): void
    {
        $this->rebuilder->apply($this->rebuilder->plan());
        $this->connection->executeStatement('ALTER TABLE e_visite ADD COLUMN zzz INT');

        $plan = $this->rebuilder->plan();

        self::assertTrue($plan->hasDestructive());
        self::assertContains('DROP COLUMN e_visite.zzz', $plan->destructive);
    }
}
