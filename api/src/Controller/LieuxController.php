<?php

namespace App\Controller;

use App\Security\Utilisateur;
use App\Service\RechercheLieux;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;
use Symfony\Component\Uid\Uuid;

/**
 * Lieux réutilisables (administration) : une salle, une commune, plus tard un point de départ ou une étape.
 *   GET /api/lieux, POST /api/lieux, PATCH et DELETE /api/lieux/{id}   { nom, commune, departement, pays, latitude, longitude }
 */
#[IsGranted(Utilisateur::ADMIN)]
final class LieuxController extends AbstractController
{
    public function __construct(private Connection $base, private RechercheLieux $recherche) {}

    #[Route('/api/lieux', methods: ['GET'])]
    public function liste(): JsonResponse
    {
        return $this->json($this->base->fetchAllAssociative('select id, nom, commune, departement, pays, latitude, longitude, google_place_id as "googlePlaceId" from evenement.lieu order by nom'));
    }

    /** Recherche dans Google Maps : ?q=… (suggestions) ; sans q, dit seulement si la recherche est configurée. */
    #[Route('/api/lieux/recherche', methods: ['GET'])]
    public function rechercher(Request $requete): JsonResponse
    {
        $q = trim((string) $requete->query->get('q', ''));
        if (!$this->recherche->disponible() || mb_strlen($q) < 3) {
            return $this->json(['disponible' => $this->recherche->disponible(), 'suggestions' => []]);
        }
        try {
            return $this->json(['disponible' => true, 'suggestions' => $this->recherche->chercher(mb_substr($q, 0, 200), $this->session($requete))]);
        } catch (\RuntimeException $e) {
            return $this->json(['detail' => $e->getMessage()], 502);
        }
    }

    #[Route('/api/lieux/recherche/{placeId}', methods: ['GET'], requirements: ['placeId' => '[A-Za-z0-9_-]{10,300}'])]
    public function detailGoogle(string $placeId, Request $requete): JsonResponse
    {
        try {
            return $this->json($this->recherche->detail($placeId, $this->session($requete)));
        } catch (\RuntimeException $e) {
            return $this->json(['detail' => $e->getMessage()], 502);
        }
    }

    private function session(Request $requete): ?string
    {
        $s = (string) $requete->query->get('session', '');

        return preg_match('/^[A-Za-z0-9-]{8,64}$/', $s) ? $s : null;
    }

    #[Route('/api/lieux', methods: ['POST'])]
    public function creer(Request $requete): JsonResponse
    {
        $d = $this->valeurs($requete);
        $id = (string) Uuid::v7();
        $this->base->transactional(fn () => $this->base->insert('evenement.lieu', ['id' => $id] + $d));

        return $this->json(['id' => $id], 201);
    }

    #[Route('/api/lieux/{id}', methods: ['PATCH'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function modifier(string $id, Request $requete): JsonResponse
    {
        $d = $this->valeurs($requete, $this->base->fetchAssociative('select nom, commune, departement, pays, latitude, longitude, google_place_id as "googlePlaceId" from evenement.lieu where id = :i', ['i' => $id]) ?: null);

        return $this->base->transactional(fn () => $this->base->update('evenement.lieu', $d, ['id' => $id]))
            ? $this->json(['id' => $id]) : $this->json(['detail' => 'Lieu inconnu.'], 404);
    }

    #[Route('/api/lieux/{id}', methods: ['DELETE'], requirements: ['id' => '[0-9a-f-]{36}'])]
    public function supprimer(string $id): JsonResponse
    {
        // Refusé (409) s'il sert à un événement ou à une exception.
        return $this->base->transactional(fn () => $this->base->delete('evenement.lieu', ['id' => $id]))
            ? $this->json(null, 204) : $this->json(['detail' => 'Lieu inconnu.'], 404);
    }

    /** Les champs du lieu, vérifiés ; en modification, ceux qui ne sont pas donnés restent ce qu'ils étaient. */
    private function valeurs(Request $requete, ?array $actuel = null): array
    {
        $d = (json_decode($requete->getContent(), true) ?: []) + ($actuel ?? ['pays' => 'FR']);
        $texte = fn (string $c, int $max = 120) => '' === ($v = mb_substr(trim((string) ($d[$c] ?? '')), 0, $max)) ? null : $v;
        $nom = $texte('nom', 150);
        if (null === $nom) {
            throw new \DomainException('nom : le nom du lieu est obligatoire.');
        }
        $pays = strtoupper((string) ($d['pays'] ?? 'FR'));
        if (!preg_match('/^[A-Z]{2}$/', $pays)) {
            throw new \DomainException('pays : code ISO à deux lettres (FR, ES…).');
        }
        $lat = $d['latitude'] ?? null;
        $lon = $d['longitude'] ?? null;
        if ((null === $lat) !== (null === $lon) || (null !== $lat && (!is_numeric($lat) || !is_numeric($lon) || abs($lat) > 90 || abs($lon) > 180))) {
            throw new \DomainException('latitude et longitude vont ensemble (degrés décimaux).');
        }

        $place = $texte('googlePlaceId', 300);
        if (null !== $place && !preg_match('/^[A-Za-z0-9_-]{10,300}$/', $place)) {
            throw new \DomainException('googlePlaceId : identifiant Google Maps invalide.');
        }

        return ['nom' => $nom, 'commune' => $texte('commune'), 'departement' => $texte('departement', 60), 'pays' => $pays, 'latitude' => $lat, 'longitude' => $lon, 'google_place_id' => $place];
    }
}
