<?php

namespace App\Controller;

use App\Security\Utilisateur;
use App\Service\Calendriers;
use App\Service\Occurrences;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

/**
 * Calendriers (administration) : des filtres enregistrés, avec un titre et un accès.
 *   GET /api/calendriers, POST /api/calendriers, PATCH et DELETE /api/calendriers/{id}
 *       { slug, titre, acces: public|lien, definition: { organisateurs: [{ id, descendants }], groupes, sousTypes, categories } }
 *   GET /api/calendriers/{id}/occurrences?du=&au=     ce que montre le calendrier (événements publics)
 */
#[IsGranted(Utilisateur::ADMIN)]
final class CalendriersController extends AbstractController
{
    public function __construct(private Calendriers $calendriers, private Occurrences $occurrences) {}

    #[Route('/api/calendriers', methods: ['GET'])]
    public function liste(): JsonResponse
    {
        return $this->json($this->calendriers->liste());
    }

    #[Route('/api/calendriers/{id}', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function lire(string $id): JsonResponse
    {
        return ($c = $this->calendriers->lire($id)) ? $this->json($c) : $this->json(['detail' => 'Calendrier inconnu.'], 404);
    }

    #[Route('/api/calendriers', methods: ['POST'])]
    public function creer(Request $requete): JsonResponse
    {
        return $this->json($this->calendriers->lire($this->calendriers->enregistrer(null, $this->corps($requete))), 201);
    }

    #[Route('/api/calendriers/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function modifier(string $id, Request $requete): JsonResponse
    {
        return $this->json($this->calendriers->lire($this->calendriers->enregistrer($id, $this->corps($requete))));
    }

    #[Route('/api/calendriers/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function supprimer(string $id): JsonResponse
    {
        return $this->calendriers->supprimer($id) ? $this->json(null, 204) : $this->json(['detail' => 'Calendrier inconnu.'], 404);
    }

    #[Route('/api/calendriers/{id}/occurrences', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function occurrencesDuCalendrier(string $id, Request $requete): JsonResponse
    {
        $c = $this->calendriers->lire($id) ?? throw $this->createNotFoundException();
        [$du, $au] = Periode::lire($requete);

        return $this->json($this->occurrences->entre($du, $au, (array) $c['definition']));
    }

    private function corps(Request $requete): array
    {
        $d = json_decode($requete->getContent(), true);
        if (!is_array($d)) {
            throw new \DomainException('Un corps JSON est attendu.');
        }

        return $d;
    }
}
