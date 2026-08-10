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

namespace App\Http\Security;

use App\Infrastructure\Persistence\Entity\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAccountStatusException;
use Symfony\Component\Security\Core\User\UserCheckerInterface;
use Symfony\Component\Security\Core\User\UserInterface;

/**
 * Refuse la connexion aux comptes désactivés.
 *
 * Sans ce contrôle, `isActive` ne serait qu'une colonne décorative : Symfony ne l'interroge
 * de lui-même nulle part. C'est ici que « on ne supprime pas un compte, on le désactive »
 * (ADR n°13) produit un effet.
 */
final class UserChecker implements UserCheckerInterface
{
    public function checkPreAuth(UserInterface $user): void
    {
        if (!$user instanceof User) {
            return;
        }

        if (!$user->isActive()) {
            // Message volontairement identique à un mot de passe erroné côté formulaire : ne pas
            // révéler qu'un compte existe mais est désactivé (énumération de comptes).
            throw new CustomUserMessageAccountStatusException('Identifiants invalides.');
        }
    }

    public function checkPostAuth(UserInterface $user, ?TokenInterface $token = null): void
    {
    }
}
