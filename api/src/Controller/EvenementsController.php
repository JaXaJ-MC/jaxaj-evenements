<?php

namespace App\Controller;

use App\Security\Utilisateur;
use App\Service\Evenements;
use App\Service\Occurrences;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Événements (administration) : uniques ou en série, avec leurs organisateurs et leurs exceptions.
 *
 *   GET    /api/evenements?q=&organisateur=
 *   POST   /api/evenements                         { titre, debut, fin | regle, valideDu, valideAu, lieu, categorie, statut,
 *   PATCH  /api/evenements/{id}                      ouvertJusqua, lienInscription, organisateurs: [{ entite, principal }] }
 *   DELETE /api/evenements/{id}
 *   POST   /api/evenements/{id}/exceptions         { jour, type: annulee|deplacee|modifiee, nouveauDebut, nouvelleFin, titre, lieu, statut }
 *   DELETE /api/exceptions/{id}
 *   GET    /api/occurrences?du=&au=                toutes les occurrences de la période, réservées comprises
 */
#[IsGranted(Utilisateur::ADMIN)]
final class EvenementsController extends AbstractController
{
    public function __construct(private Evenements $evenements, private Occurrences $occurrences) {}

    #[Route('/api/evenements', methods: ['GET'])]
    public function liste(Request $requete): JsonResponse
    {
        $o = $requete->query->get('organisateur');

        return $this->json($this->evenements->liste($requete->query->get('q'), is_string($o) && Uuid::isValid($o) ? $o : null));
    }

    #[Route('/api/evenements/{id}', methods: ['GET'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function lire(string $id): JsonResponse
    {
        return ($e = $this->evenements->lire($id)) ? $this->json($e) : $this->json(['detail' => 'Événement inconnu.'], 404);
    }

    #[Route('/api/evenements', methods: ['POST'])]
    public function creer(Request $requete): JsonResponse
    {
        return $this->json($this->evenements->lire($this->evenements->enregistrer(null, $this->corps($requete))), 201);
    }

    #[Route('/api/evenements/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function modifier(string $id, Request $requete): JsonResponse
    {
        return $this->json($this->evenements->lire($this->evenements->enregistrer($id, $this->corps($requete))));
    }

    #[Route('/api/evenements/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function supprimer(string $id): JsonResponse
    {
        return $this->evenements->supprimer($id) ? $this->json(null, 204) : $this->json(['detail' => 'Événement inconnu.'], 404);
    }

    #[Route('/api/evenements/{id}/exceptions', methods: ['POST'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function ajouterException(string $id, Request $requete): JsonResponse
    {
        $this->evenements->ajouterException($id, $this->corps($requete));

        return $this->json($this->evenements->lire($id), 201);
    }

    #[Route('/api/exceptions/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function retirerException(string $id): JsonResponse
    {
        return $this->evenements->retirerException($id) ? $this->json(null, 204) : $this->json(['detail' => 'Exception inconnue.'], 404);
    }

    #[Route('/api/occurrences', methods: ['GET'])]
    public function occurrences(Request $requete): JsonResponse
    {
        [$du, $au] = Periode::lire($requete);

        return $this->json($this->occurrences->entre($du, $au, [], publicSeulement: false));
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
