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

namespace App\Http\Controller;

use App\Application\Metadata\MetadataRegistry;
use App\Domain\Query\Direction;
use App\Domain\Query\Exception\InvalidQuery;
use App\Domain\Query\RecordQuery;
use App\Domain\Query\Sort;
use App\Infrastructure\Persistence\EntityRepository;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Liste **n'importe quelle** entité dynamique — un seul contrôleur pour toutes, puisqu'il n'y a
 * rien de spécifique à écrire : les colonnes, les types et les tris viennent des métadonnées.
 *
 * L'état de la liste (tri, page) vit dans l'**URL** et non dans une session : une liste triée se
 * partage par copier-coller, se recharge, revient par le bouton Précédent. HTMX ne remplace que
 * le tableau, mais met tout de même l'URL à jour (`hx-push-url`) pour préserver cette propriété.
 */
final class EntityListController extends AbstractController
{
    private const int PER_PAGE = 25;

    public function __construct(
        private readonly MetadataRegistry $registry,
        private readonly EntityRepository $repository,
    ) {
    }

    #[Route('/e/{entity}', name: 'entity_list', requirements: ['entity' => '[a-z][a-z0-9_]*'], methods: ['GET'])]
    public function list(string $entity, Request $request): Response
    {
        $definition = $this->registry->entity($entity)
            ?? throw $this->createNotFoundException(\sprintf('Entité "%s" inconnue.', $entity));

        $page = max(1, $request->query->getInt('page', 1));
        $sortField = $request->query->getString('sort');
        $direction = Direction::tryFrom($request->query->getString('dir')) ?? Direction::Asc;

        try {
            $result = $this->repository->list($entity, new RecordQuery(
                sort: '' === $sortField ? [] : [new Sort($sortField, $direction)],
                limit: self::PER_PAGE,
                offset: ($page - 1) * self::PER_PAGE
            ));
        } catch (InvalidQuery $exception) {
            // Un champ inconnu ne vient jamais de l'application : c'est une URL forgée à la main.
            throw new BadRequestHttpException($exception->getMessage(), $exception);
        }

        return $this->render($this->template($request), [
            'entity' => $entity,
            'definition' => $definition,
            'result' => $result,
            'page' => $page,
            'pages' => max(1, (int) ceil($result->total / self::PER_PAGE)),
            'sortField' => $sortField,
            'direction' => $direction,
        ]);
    }

    /**
     * Requête HTMX → seul le fragment de tableau repart ; navigation classique → la page entière.
     * Le même contrôleur sert les deux, sans quoi il faudrait dupliquer la préparation des données
     * (et l'écran cesserait de fonctionner sans JavaScript).
     */
    private function template(Request $request): string
    {
        return $request->headers->has('HX-Request')
            ? 'components/record_table.html.twig'
            : 'entity/list.html.twig';
    }
}
