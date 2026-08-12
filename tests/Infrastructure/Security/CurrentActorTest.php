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

namespace App\Tests\Infrastructure\Security;

use App\Infrastructure\Persistence\Entity\User;
use App\Infrastructure\Security\CurrentActor;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\SecurityBundle\Security;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Les trois cas où il n'y a **rien** à écrire dans `created_by_id`. Le chemin nominal (un compte
 * réel, donc un identifiant réel) exige la base : il est couvert par `EntityRepositoryTest`.
 */
final class CurrentActorTest extends TestCase
{
    public function testNoAuthenticatedUserYieldsNull(): void
    {
        // CLI, worker Messenger, fixtures : aucun jeton de pare-feu.
        self::assertNull($this->actorFor(null)->id());
    }

    public function testForeignUserImplementationYieldsNull(): void
    {
        // Un `UserInterface` qui n'est pas un compte de la base (jeton d'API, provider en
        // mémoire) n'a aucun identifiant persisté à référencer.
        self::assertNull($this->actorFor($this->createStub(UserInterface::class))->id());
    }

    public function testUnpersistedAccountYieldsNull(): void
    {
        // Sans identité en base, écrire la valeur violerait la clé étrangère (ADR n°13) : mieux
        // vaut « le système » qu'un identifiant inventé.
        $user = new User('nouveau@example.test', 'A', 'B');

        self::assertNull($this->actorFor($user)->id());
    }

    private function actorFor(?UserInterface $user): CurrentActor
    {
        // Stub et non mock : on décrit ce que `Security` *rend*, on ne vérifie aucune interaction.
        $security = $this->createStub(Security::class);
        $security->method('getUser')->willReturn($user);

        return new CurrentActor($security);
    }
}
