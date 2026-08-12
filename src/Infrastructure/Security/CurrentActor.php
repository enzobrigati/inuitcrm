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

namespace App\Infrastructure\Security;

use App\Infrastructure\Persistence\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;

/**
 * Qui agit — le pendant du `ClockInterface` (« quand ») pour le chemin d'écriture.
 *
 * Point unique de traduction « jeton Symfony → identifiant » : le `instanceof User` s'écrit ici
 * et nulle part ailleurs. Sans lui, l'entité **ORM** entrerait dans le code **DBAL** des entités
 * dynamiques — la frontière de persistance (§2) franchie par le code même qui doit la juger
 * (ADR n°1). Ses futurs appelants (filtre ACL de `list`, cas d'usage) la traduiraient chacun
 * de leur côté.
 *
 * Rend `null` hors contexte authentifié — CLI, worker Messenger, fixtures : `created_by_id` vide
 * s'y lit « le système ». Aucun compte technique fictif à inventer (même motif qu'en ADR n°16 :
 * il fuiterait dans chaque sélecteur d'utilisateur et chaque statistique de charge).
 *
 * Classe concrète et non interface, délibérément : une seule source d'acteur existe aujourd'hui.
 * La seconde (un handler Messenger n'a pas de jeton de pare-feu et devra porter son acteur dans
 * le message) justifiera l'extraction — refactor mécanique, décision réversible.
 */
final readonly class CurrentActor
{
    public function __construct(
        private Security $security,
    ) {
    }

    /** Identifiant du compte connecté, `null` si personne — jamais un identifiant de repli. */
    public function id(): ?int
    {
        $user = $this->security->getUser();

        // Tout `UserInterface` n'est pas un compte de la base : un jeton d'API ou un provider
        // en mémoire n'a pas d'identifiant persisté, donc rien à écrire dans `created_by_id`.
        return $user instanceof User ? $user->getId() : null;
    }
}
