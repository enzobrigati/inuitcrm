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

namespace App\Tests\Domain\Query;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use App\Domain\Query\Direction;
use App\Domain\Query\Exception\InvalidQuery;
use App\Domain\Query\Filter;
use App\Domain\Query\Operator;
use App\Domain\Query\RecordQuery;
use App\Domain\Query\Sort;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;

/**
 * La requête prouve sa conformité au référentiel — sans base, sans conteneur : ces trois refus
 * étaient auparavant vérifiés par des tests d'intégration qui bootaient le kernel et rebâtissaient
 * une table Postgres pour observer une boucle `foreach`.
 */
final class RecordQueryTest extends TestCase
{
    public function testAcceptsDeclaredFields(): void
    {
        $this->expectNotToPerformAssertions();

        (new RecordQuery(
            filters: [new Filter('langue', Operator::Equals, 'fr')],
            sort: [new Sort('date', Direction::Desc)],
            fields: ['langue', 'date'],
        ))->validateAgainst(self::visite());
    }

    public function testRejectsUnknownFilterField(): void
    {
        $this->expectException(InvalidQuery::class);

        (new RecordQuery(filters: [new Filter('inconnu', Operator::Equals, 'x')]))
            ->validateAgainst(self::visite());
    }

    /**
     * Le cas qui compte pour la sécurité : un nom de colonne ne peut pas être un paramètre lié,
     * il finit concaténé dans le SQL. La confrontation aux métadonnées est ce qui empêche une
     * requête HTTP de dicter la clause `ORDER BY`.
     */
    public function testRejectsUnknownSortField(): void
    {
        $this->expectException(InvalidQuery::class);

        (new RecordQuery(sort: [new Sort('id; DROP TABLE e_visite')]))
            ->validateAgainst(self::visite());
    }

    public function testRejectsUnknownProjectedField(): void
    {
        $this->expectException(InvalidQuery::class);

        (new RecordQuery(fields: ['inconnu']))->validateAgainst(self::visite());
    }

    /** Une colonne système n'est pas un champ déclaré : trier dessus demandera une liste blanche. */
    public function testRejectsSystemColumn(): void
    {
        $this->expectException(InvalidQuery::class);

        (new RecordQuery(sort: [new Sort('created_at')]))->validateAgainst(self::visite());
    }

    public function testRejectsMeaninglessPagination(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecordQuery(limit: 0);
    }

    public function testRejectsEmptyProjection(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new RecordQuery(fields: []);
    }

    private static function visite(): EntityDefinition
    {
        return new EntityDefinition('visite', [
            new FieldDefinition('date', FieldType::Date),
            new FieldDefinition('langue', FieldType::String),
        ]);
    }
}
