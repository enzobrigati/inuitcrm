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

use App\Infrastructure\Persistence\UserRepository;
use Doctrine\Common\Collections\ArrayCollection;
use Doctrine\Common\Collections\Collection;
use Doctrine\ORM\Mapping as ORM;
use Symfony\Component\Security\Core\User\EquatableInterface;
use Symfony\Component\Security\Core\User\PasswordAuthenticatedUserInterface;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Validator\Constraints as Assert;
use UnexpectedValueException;

/**
 * Compte de connexion — volontairement minimal (ADR n°17).
 *
 * Tout champ posé ici échappe au moteur de métadonnées : ni renommable, ni masquable,
 * ni complétable depuis l'admin. Les données métier sur les personnes iront dans une
 * entité dynamique (`Collaborateur`, `Guide`…) reliée à ce compte. Le compte n'est pas la fiche.
 *
 * Non `final` : Doctrine génère ses proxies par héritage (`ProxyFactory` : `extends <className>`),
 * une entité finale casse le lazy loading.
 */
#[ORM\Entity(repositoryClass: UserRepository::class)]
#[ORM\Table(name: 'users')]
#[ORM\UniqueConstraint(name: 'uniq_users_email', fields: ['email'])]
class User implements UserInterface, PasswordAuthenticatedUserInterface, EquatableInterface
{
    #[ORM\Id]
    #[ORM\GeneratedValue]
    #[ORM\Column]
    private ?int $id = null;

    #[ORM\Column(length: 180)]
    #[Assert\NotBlank]
    #[Assert\Email]
    private string $email;

    /**
     * Rôles **Symfony** (`access_control`, `isGranted()`) — à ne pas confondre avec le futur
     * `Role` ACL du CRM (« entité Visite, lecture = own »), qui est une autre notion.
     *
     * @var list<string>
     */
    #[ORM\Column]
    private array $roles = [];

    /**
     * Empreinte du mot de passe, jamais le mot de passe. Non initialisée plutôt que `null` :
     * la colonne est `NOT NULL` (un compte persisté a toujours un mot de passe), mais le hachage
     * exige l'objet `User` lui-même — il ne peut donc pas passer par le constructeur.
     */
    #[ORM\Column]
    private string $password;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    private string $firstName;

    #[ORM\Column(length: 255)]
    #[Assert\NotBlank]
    private string $lastName;

    /**
     * Couper l'accès d'un salarié parti sans rien perdre de son historique : un compte reste
     * référencé par `owner_id`, `created_by_id` et les journaux. La suppression est de toute
     * façon refusée par la base (`ON DELETE NO ACTION`, ADR n°13) — ici c'est la sortie normale.
     */
    #[ORM\Column(options: ['default' => true])]
    private bool $isActive = true;

    /**
     * Équipes d'appartenance — base du niveau ACL `team`. Plates (ADR n°13) : une hiérarchie
     * ne changerait que le *calcul* de la liste d'identifiants, pas la forme de la requête.
     *
     * @var Collection<int, Team>
     */
    #[ORM\ManyToMany(targetEntity: Team::class, inversedBy: 'users')]
    #[ORM\JoinTable(name: 'user_teams')]
    private Collection $teams;

    /**
     * Champs requis dans le constructeur : un compte sans e-mail ni nom n'a pas de sens, et
     * l'état invalide ne doit pas être représentable (même règle que `EntityDefinition`).
     * Doctrine hydrate par réflexion, il ne passe pas par ici.
     */
    public function __construct(string $email, string $firstName, string $lastName)
    {
        $this->email = $email;
        $this->firstName = $firstName;
        $this->lastName = $lastName;
        $this->teams = new ArrayCollection();
    }

    public function getId(): ?int
    {
        return $this->id;
    }

    public function getEmail(): string
    {
        return $this->email;
    }

    public function setEmail(string $email): static
    {
        $this->email = $email;

        return $this;
    }

    /**
     * Identifiant de connexion. Le changer déconnecte les sessions en cours — accepté,
     * un changement d'e-mail reste rare.
     *
     * Le vide est refusé ici et non par une contrainte : `Assert\NotBlank` ne s'exécute que
     * si le Validator est appelé (formulaires), jamais au `new` ni au `flush()`. Un e-mail vide
     * en base est un état corrompu — mieux vaut échouer que d'authentifier un identifiant vide.
     *
     * @see UserInterface
     */
    public function getUserIdentifier(): string
    {
        if ('' === $this->email) {
            throw new UnexpectedValueException(\sprintf('Compte %s : e-mail vide, identifiant de connexion inutilisable.', null !== $this->id ? '#'.$this->id : 'non persisté'));
        }

        return $this->email;
    }

    /**
     * @see UserInterface
     *
     * @return list<string>
     */
    public function getRoles(): array
    {
        $roles = $this->roles;
        $roles[] = 'ROLE_USER'; // socle garanti

        // array_values : array_unique préserve les clés, ce qui ne serait plus une list.
        return array_values(array_unique($roles));
    }

    /**
     * @param list<string> $roles
     */
    public function setRoles(array $roles): static
    {
        $this->roles = $roles;

        return $this;
    }

    /**
     * Comparé au rechargement de la session (compte en base ↔ compte sérialisé) : toute
     * différence invalide le jeton et déconnecte.
     *
     * Indispensable, car le `UserChecker` n'est consulté qu'à **l'authentification** : sans ça,
     * désactiver un compte ou lui retirer un rôle resterait sans effet jusqu'à l'expiration de
     * sa session — soit potentiellement des heures d'accès après la révocation.
     *
     * @see EquatableInterface
     */
    public function isEqualTo(UserInterface $user): bool
    {
        if (!$user instanceof self) {
            return false;
        }

        return $user->isActive === $this->isActive
            && $user->getRoles() === $this->getRoles();
    }

    /**
     * @see PasswordAuthenticatedUserInterface
     */
    public function getPassword(): ?string
    {
        return $this->password ?? null;
    }

    public function setPassword(string $password): static
    {
        $this->password = $password;

        return $this;
    }

    public function getFirstName(): string
    {
        return $this->firstName;
    }

    public function setFirstName(string $firstName): static
    {
        $this->firstName = $firstName;

        return $this;
    }

    public function getLastName(): string
    {
        return $this->lastName;
    }

    public function setLastName(string $lastName): static
    {
        $this->lastName = $lastName;

        return $this;
    }

    public function isActive(): bool
    {
        return $this->isActive;
    }

    public function setActive(bool $isActive): static
    {
        $this->isActive = $isActive;

        return $this;
    }

    /**
     * @return Collection<int, Team>
     */
    public function getTeams(): Collection
    {
        return $this->teams;
    }

    public function addTeam(Team $team): static
    {
        if (!$this->teams->contains($team)) {
            $this->teams->add($team);
            $team->getUsers()->add($this);
        }

        return $this;
    }

    public function removeTeam(Team $team): static
    {
        if ($this->teams->removeElement($team)) {
            $team->getUsers()->removeElement($this);
        }

        return $this;
    }

    /**
     * Empêche l'empreinte du mot de passe de transiter en session (Symfony 7.3+) : elle y est
     * remplacée par un condensé non réversible, suffisant pour invalider la session si le mot
     * de passe change.
     *
     * @return array<string, mixed>
     */
    public function __serialize(): array
    {
        // Le cast d'objet produit des clés manglées (« \0Classe\0propriete ») : c'est ce format
        // que PHP attend au réveil. Recopie explicite plutôt que cast direct — le cast est typé
        // array<mixed, mixed>, et forcer un type de clé sans le prouver masquerait une erreur.
        $data = [];
        foreach ((array) $this as $property => $value) {
            $data[(string) $property] = $value;
        }

        // `?? ''` : la propriété est typée non-nullable mais peut ne pas être initialisée
        // (compte neuf dont le mot de passe n'est pas encore haché).
        $data["\0".self::class."\0password"] = hash('crc32c', $this->password ?? '');

        return $data;
    }
}
