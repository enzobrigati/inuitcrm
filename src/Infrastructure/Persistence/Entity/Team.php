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

namespace App\Infrastructure\Persistence\Entity;

use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Validator\Constraints as Assert;

/**
 * Regroupement d'utilisateurs — base du niveau ACL `team` (ADR n°13).
 *
 * **Plate** : pas de hiérarchie. Le filtre de liste reçoit une *liste* d'identifiants
 * d'équipes ; une hiérarchie ne changerait que le calcul de cette liste, pas la forme de la
 * requête — donc un ajout, jamais une reprise.
 *
 * Non `final` : proxies Doctrine par héritage (cf. {@see User}).
 */
#[ORM\Entity]
#[ORM\Table(name: 'teams')]
#[ORM\UniqueConstraint(name: 'uniq_teams_name', fields: ['name'])]
class Team
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    /** Unique : deux équipes homonymes rendraient tout partage ambigu à l'œil. */
    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    private string $name;

    /**
     * Côté inverse : c'est {@see User} qui porte la table de jointure.
     *
     * @var Collection<int, User>
     */
    #[ORM\ManyToMany(targetEntity: User::class, mappedBy: 'teams')]
    private Collection $users;

    public function __construct(string $name)
    {
        $this->name = $name;
        $this->users = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function setName(string $name): static
    {
        $this->name = $name;

        return $this;
    }

    /**
     * @return Collection<int, User>
     */
    public function getUsers(): Collection
    {
        return $this->users;
    }
}
