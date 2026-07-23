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

namespace App\Tests\Console;

use App\Infrastructure\Persistence\Schema\SchemaRebuilder;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Test d'intégration du garde-fou de la commande : ce qu'on protège vraiment, c'est
 * « ne rien détruire sans --force » et « ne rien appliquer en dry-run ». Même isolation
 * par transaction que le service (rollback en fin de test).
 */
final class RebuildCommandTest extends KernelTestCase
{
    private Connection $connection;
    private CommandTester $tester;

    protected function setUp(): void
    {
        $kernel = self::bootKernel();
        $this->connection = self::getContainer()->get(Connection::class);

        $this->connection->executeStatement('DROP TABLE IF EXISTS e_visite');
        $this->connection->beginTransaction();

        $application = new Application($kernel);
        $this->tester = new CommandTester($application->find('crm:rebuild'));
    }

    protected function tearDown(): void
    {
        if ($this->connection->isTransactionActive()) {
            $this->connection->rollBack();
        }

        parent::tearDown();
    }

    public function testDryRunAppliesNothing(): void
    {
        $this->tester->execute(['--dry-run' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertFalse($this->tableExists('e_visite'), 'dry-run ne doit rien créer');
    }

    public function testDestructiveIsBlockedWithoutForce(): void
    {
        // Base conforme, puis une colonne parasite → le prochain rebuild voudrait la DROP.
        self::getContainer()->get(SchemaRebuilder::class)->apply(
            self::getContainer()->get(SchemaRebuilder::class)->plan(),
        );
        $this->connection->executeStatement('ALTER TABLE e_visite ADD COLUMN zzz INT');

        $exitCode = $this->tester->execute([]);

        self::assertSame(Command::FAILURE, $exitCode);
        self::assertTrue($this->columnExists('e_visite', 'zzz'), 'sans --force, rien ne doit être détruit');
    }

    public function testForceAppliesDestructive(): void
    {
        self::getContainer()->get(SchemaRebuilder::class)->apply(
            self::getContainer()->get(SchemaRebuilder::class)->plan(),
        );
        $this->connection->executeStatement('ALTER TABLE e_visite ADD COLUMN zzz INT');

        $this->tester->execute(['--force' => true]);

        $this->tester->assertCommandIsSuccessful();
        self::assertFalse($this->columnExists('e_visite', 'zzz'), 'avec --force, la colonne doit être supprimée');
    }

    private function tableExists(string $table): bool
    {
        return $this->connection->createSchemaManager()->tableExists($table);
    }

    /**
     * @param non-empty-string $table
     */
    private function columnExists(string $table, string $column): bool
    {
        foreach ($this->connection->createSchemaManager()->introspectTableColumnsByUnquotedName($table) as $existing) {
            if ($existing->getObjectName()->getIdentifier()->getValue() === $column) {
                return true;
            }
        }

        return false;
    }
}
