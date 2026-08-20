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
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class HomeController extends AbstractController
{
    public function __construct(
        private readonly MetadataRegistry $registry,
    ) {
    }

    #[Route('/', name: 'home', methods: ['GET'])]
    public function index(): Response
    {
        // Les entités disponibles viennent du registre : rien n'est écrit en dur, un module qui
        // en livre une nouvelle la voit apparaître ici. Préfiguration de la future navigation.
        // Les définitions entières et non leurs noms : le menu affiche des libellés.
        return $this->render('home/index.html.twig', [
            'entities' => $this->registry->entities(),
        ]);
    }
}
