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

namespace App\Tests\Infrastructure\Persistence\Acl;

use App\Domain\Metadata\EntityDefinition;
use App\Domain\Metadata\FieldDefinition;
use App\Domain\Metadata\FieldType;
use App\Infrastructure\Persistence\Acl\AccessCondition;
use App\Infrastructure\Persistence\Acl\AccessConstraint;
use App\Infrastructure\Persistence\Acl\AccessFilter;
use App\Infrastructure\Persistence\Acl\UnrestrictedAccess;
use PHPUnit\Framework\TestCase;

/**
 * La forme du filtre, seule partie non rétro-fittable du système (ADR n°14) : des sources d'accès
 * indépendantes, assemblées en `OR`, sans qu'aucune n'ait à connaître les autres.
 */
final class AccessFilterTest extends TestCase
{
    public function testSourcesAreJoinedByOr(): void
    {
        $filter = new AccessFilter([
            self::constraint(new AccessCondition('r.owner_id = :acl_me', ['acl_me' => 7], ['acl_me' => 'bigint'])),
            self::constraint(new AccessCondition('r.id IN (SELECT record_id FROM partage)')),
        ]);

        $condition = $filter->condition(self::definition(), 'r');

        self::assertSame('(r.owner_id = :acl_me) OR (r.id IN (SELECT record_id FROM partage))', $condition->sql);
        self::assertSame(['acl_me' => 7], $condition->parameters);
        self::assertSame(['acl_me' => 'bigint'], $condition->types);
    }

    /** Un vecteur d'accès s'ajoute sans que le filtre soit réécrit : c'est tout l'enjeu de l'ADR n°14. */
    public function testAddingASourceOnlyExtendsTheDisjunction(): void
    {
        $first = self::constraint(new AccessCondition('A'));
        $second = self::constraint(new AccessCondition('B'));

        self::assertSame('(A)', (new AccessFilter([$first]))->condition(self::definition(), 'r')->sql);
        self::assertSame('(A) OR (B)', (new AccessFilter([$first, $second]))->condition(self::definition(), 'r')->sql);
    }

    /** Une source hors de son champ disparaît de la disjonction — sans l'élargir ni la restreindre. */
    public function testInapplicableSourceIsSkipped(): void
    {
        $filter = new AccessFilter([self::constraint(null), self::constraint(new AccessCondition('B'))]);

        self::assertSame('(B)', $filter->condition(self::definition(), 'r')->sql);
    }

    /**
     * Aucune source → aucune ligne (ADR n°16). L'inverse ferait de tout contributeur mal
     * enregistré une fuite silencieuse.
     */
    public function testNoSourceDeniesEverything(): void
    {
        self::assertSame('FALSE', (new AccessFilter([]))->condition(self::definition(), 'r')->sql);
    }

    /** Le régime ouvert actuel est *déclaré*, pas obtenu par omission. */
    public function testUnrestrictedAccessGrantsEverything(): void
    {
        $filter = new AccessFilter([new UnrestrictedAccess()]);

        self::assertSame('(TRUE)', $filter->condition(self::definition(), 'r')->sql);
    }

    /** Deux sources peuvent nommer leur paramètre pareil sans se connaître : le préfixe les sépare. */
    public function testEachSourceReceivesItsOwnParameterPrefix(): void
    {
        $spy = new class implements AccessConstraint {
            /** @var list<string> */
            public array $received = [];

            public function condition(EntityDefinition $definition, string $alias, string $parameterPrefix): AccessCondition
            {
                $this->received[] = $parameterPrefix;

                return new AccessCondition(\sprintf('%sok', $parameterPrefix));
            }
        };

        $condition = (new AccessFilter([$spy, $spy]))->condition(self::definition(), 'r');

        self::assertSame(['acl0_', 'acl1_'], $spy->received);
        self::assertSame('(acl0_ok) OR (acl1_ok)', $condition->sql);
    }

    private static function constraint(?AccessCondition $condition): AccessConstraint
    {
        return new class($condition) implements AccessConstraint {
            public function __construct(private readonly ?AccessCondition $condition)
            {
            }

            public function condition(EntityDefinition $definition, string $alias, string $parameterPrefix): ?AccessCondition
            {
                return $this->condition;
            }
        };
    }

    private static function definition(): EntityDefinition
    {
        return new EntityDefinition('visite', [new FieldDefinition('langue', FieldType::String)]);
    }
}
