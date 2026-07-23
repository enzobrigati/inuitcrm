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

namespace App\Infrastructure\Persistence\Schema;

use App\Application\Metadata\MetadataRegistry;
use App\Infrastructure\Persistence\TableNaming;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\DBAL\Schema\SchemaDiff;

/**
 * Cœur du rebuild (ADR n°11, apply-direct) : confronte le schéma *cible* (déduit des
 * métadonnées) au schéma *réel* de la base, et matérialise l'écart à chaud — sans migration
 * versionnée. Ne raisonne que sur le périmètre du moteur (tables préfixées « e_ »).
 */
final readonly class SchemaRebuilder
{
    public function __construct(
        private Connection $connection,
        private SchemaFactory $schemaFactory,
        private MetadataRegistry $registry,
    ) {
    }

    public function plan(): RebuildPlan
    {
        $target = $this->schemaFactory->createSchema($this->registry->entities());
        $current = $this->introspectManagedSchema();

        // compareSchemas(ancien, nouveau) : le diff transforme le réel vers la cible.
        $diff = $this->connection->createSchemaManager()
            ->createComparator()
            ->compareSchemas($current, $target);

        $statements = $this->connection->getDatabasePlatform()->getAlterSchemaSQL($diff);

        return new RebuildPlan($statements, $this->collectDestructive($diff));
    }

    public function apply(RebuildPlan $plan): void
    {
        foreach ($plan->statements as $statement) {
            $this->connection->executeStatement($statement);
        }
    }

    /**
     * Schéma réel restreint aux tables du moteur. Le filtre borne l'introspection en amont :
     * le rebuild ne voit jamais les tables techniques (migrations, messenger, users…), donc
     * ne peut structurellement pas les diffuser en DROP. Restauré aussitôt — le filtre vit sur
     * la connexion partagée, on ne le laisse pas fuiter au-delà de cette lecture.
     */
    private function introspectManagedSchema(): Schema
    {
        $config = $this->connection->getConfiguration();
        $previous = $config->getSchemaAssetsFilter();
        $config->setSchemaAssetsFilter(
            static fn (string $name): bool => str_starts_with($name, TableNaming::PREFIX),
        );

        try {
            return $this->connection->createSchemaManager()->introspectSchema();
        } finally {
            $config->setSchemaAssetsFilter($previous);
        }
    }

    /**
     * Opérations qui *détruisent* de la structure (et donc des données) : DROP de table ou de
     * colonne. Servent au garde-fou « destructif confirmé » (ADR n°11). Limite v0 assumée : une
     * *modification* de colonne (ex. rétrécir un type) peut aussi perdre des données, mais n'est
     * pas encore classée ici — l'analyse fine du narrowing est repoussée.
     *
     * @return list<string>
     */
    private function collectDestructive(SchemaDiff $diff): array
    {
        $operations = [];

        foreach ($diff->getDroppedTables() as $table) {
            $operations[] = \sprintf('DROP TABLE %s', $table->getObjectName()->getUnqualifiedName()->getValue());
        }

        foreach ($diff->getAlteredTables() as $tableDiff) {
            $table = $tableDiff->getOldTable()->getObjectName()->getUnqualifiedName()->getValue();
            foreach ($tableDiff->getDroppedColumns() as $column) {
                $operations[] = \sprintf('DROP COLUMN %s.%s', $table, $column->getObjectName()->getIdentifier()->getValue());
            }
        }

        return $operations;
    }
}
