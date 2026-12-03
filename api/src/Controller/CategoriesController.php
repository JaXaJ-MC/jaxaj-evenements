<?php

namespace App\Controller;

use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\Routing\Attribute\Route;

/** Catégories d'événements. GET /api/categories (tout compte connecté) */
final class CategoriesController extends AbstractController
{
    #[Route('/api/categories', methods: ['GET'])]
    public function __invoke(Connection $base): JsonResponse
    {
        return $this->json($base->fetchAllAssociative('select code, libelle from evenement.categorie order by ordre'));
    }
}
